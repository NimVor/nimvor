package backup

import (
	"archive/tar"
	"bufio"
	"bytes"
	"context"
	"fmt"
	"io"
	"os"
	"strings"
)

// DrillPart is what the restore drill found in one part of a backup.
type DrillPart struct {
	Name   string `json:"name"`
	Kind   string `json:"kind"`
	OK     bool   `json:"ok"`
	Detail string `json:"detail"`
}

// Drill proves a website backup can be restored without restoring it: every part is fetched (from remote storage when it is not here),
// checked against its checksum, decrypted with the backup key and decompressed, and its contents are read end to end — the file archive is
// walked entry by entry, a database dump must look like a complete dump. Nothing on the host is written (the data is read and discarded),
// so it is safe to run on a live website and as often as wanted. With remoteOnly the local copy is ignored and every part is downloaded from
// remote storage, which proves the copy stored off the server (not the one still here) can be restored. An archive that fails here would fail the real restore.
func (s Service) Drill(ctx context.Context, domain, id string, remote *Remote, remoteOnly bool, log io.Writer) (map[string]any, error) {
	m, dir, err := s.Load(domain, id)
	if err != nil {
		return nil, fmt.Errorf("the backup was not found")
	}
	if remoteOnly && (remote == nil || m.Remote == nil) {
		return nil, fmt.Errorf("this backup has no copy in remote storage to check")
	}
	var parts []DrillPart
	var totalBytes int64
	allOK := true
	fail := func(f FileEntry, msg string) {
		allOK = false
		parts = append(parts, DrillPart{Name: f.Name, Kind: f.Kind, Detail: msg})
		fmt.Fprintf(log, "FAILED %s: %s\n", f.Name, msg)
	}
	for _, f := range m.Files {
		if err := ctx.Err(); err != nil {
			return nil, err
		}
		fmt.Fprintf(log, "Checking %s…\n", f.Name)
		p, downloaded, err := s.fetchFrom(ctx, m, dir, f, remote, log, remoteOnly)
		if err != nil {
			fail(f, err.Error())
			continue
		}
		r, closeFn, err := s.open(m, p)
		if err != nil {
			fail(f, err.Error())
			if downloaded {
				removeQuiet(p)
			}
			continue
		}
		var detail string
		var n int64
		switch f.Kind {
		case "files":
			detail, n, err = drillTar(r)
		case "database":
			detail, n, err = drillDump(r)
		default:
			detail, n, err = drillTar(r)
		}
		closeFn()
		if downloaded {
			removeQuiet(p)
		}
		if err != nil {
			fail(f, err.Error())
			continue
		}
		totalBytes += n
		parts = append(parts, DrillPart{Name: f.Name, Kind: f.Kind, OK: true, Detail: detail})
		fmt.Fprintf(log, "OK %s: %s\n", f.Name, detail)
	}
	if len(m.Files) == 0 {
		allOK = false
		parts = append(parts, DrillPart{Name: "(none)", Detail: "the backup lists no files"})
	}
	return map[string]any{"id": m.ID, "ok": allOK, "parts": parts, "bytes": totalBytes, "encrypted": m.Encrypted, "remote_only": remoteOnly}, nil
}

// drillTar walks an archive to its end: every header and every file's bytes must be readable.
func drillTar(r io.Reader) (string, int64, error) {
	tail := &tailReader{r: r}
	tr := tar.NewReader(tail)
	var entries int
	var bytesRead int64
	for {
		h, err := tr.Next()
		if err == io.EOF {
			break
		}
		if err != nil {
			return "", 0, fmt.Errorf("the archive is damaged after %d entries: %v", entries, err)
		}
		entries++
		if h.Typeflag == tar.TypeReg {
			n, err := io.Copy(io.Discard, tr)
			bytesRead += n
			if err != nil {
				return "", 0, fmt.Errorf("%s could not be read to its end: %v", h.Name, err)
			}
		}
	}
	if entries == 0 {
		return "", 0, fmt.Errorf("the archive is empty")
	}
	// A finished archive ends with two empty blocks; Go's reader also calls an archive cut off between two entries finished.
	if _, err := io.Copy(io.Discard, tail); err != nil {
		return "", 0, fmt.Errorf("the archive could not be read to its end: %v", err)
	}
	if !tail.endsWithZeros(1024) {
		return "", 0, fmt.Errorf("the archive is damaged: it was cut off after %d entries (no end marker)", entries)
	}
	return fmt.Sprintf("%d entries, %s of file data readable", entries, humanBytes(bytesRead)), bytesRead, nil
}

// drillDump reads a database dump to its end and checks that it is a finished mysqldump: it has statements, and its last lines are the
// dump's own completion marker (a dump cut short has none).
func drillDump(r io.Reader) (string, int64, error) {
	br := bufio.NewReaderSize(r, 1<<20)
	var n int64
	var statements int
	tail := make([]byte, 0, 512)
	buf := make([]byte, 1<<20)
	for {
		k, err := br.Read(buf)
		if k > 0 {
			n += int64(k)
			chunk := buf[:k]
			statements += bytes.Count(chunk, []byte("CREATE TABLE")) + bytes.Count(chunk, []byte("INSERT INTO"))
			tail = append(tail, chunk...)
			if len(tail) > 512 {
				tail = tail[len(tail)-512:]
			}
		}
		if err == io.EOF {
			break
		}
		if err != nil {
			return "", 0, fmt.Errorf("the dump could not be read to its end: %v", err)
		}
	}
	if n == 0 {
		return "", 0, fmt.Errorf("the dump is empty")
	}
	if !strings.Contains(string(tail), "Dump completed") {
		return "", 0, fmt.Errorf("the dump has no completion marker: it was cut short")
	}
	return fmt.Sprintf("%s, %d CREATE/INSERT statements, complete", humanBytes(n), statements), n, nil
}

func humanBytes(n int64) string {
	switch {
	case n >= 1<<30:
		return fmt.Sprintf("%.1f GB", float64(n)/(1<<30))
	case n >= 1<<20:
		return fmt.Sprintf("%.1f MB", float64(n)/(1<<20))
	case n >= 1<<10:
		return fmt.Sprintf("%.1f KB", float64(n)/(1<<10))
	}
	return fmt.Sprintf("%d B", n)
}

// tailReader remembers the last bytes read through it.
type tailReader struct {
	r    io.Reader
	last []byte
	n    int64
}

func (t *tailReader) Read(p []byte) (int, error) {
	n, err := t.r.Read(p)
	if n > 0 {
		t.n += int64(n)
		t.last = append(t.last, p[:n]...)
		if len(t.last) > 4096 {
			t.last = t.last[len(t.last)-4096:]
		}
	}
	return n, err
}

// endsWithZeros reports whether the stream's last n bytes are all zero (and there are at least that many).
func (t *tailReader) endsWithZeros(n int) bool {
	if t.n < int64(n) || len(t.last) < n {
		return false
	}
	for _, b := range t.last[len(t.last)-n:] {
		if b != 0 {
			return false
		}
	}
	return true
}

func removeQuiet(p string) { _ = os.Remove(p) }
