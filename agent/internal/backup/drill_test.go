package backup

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func gz(t *testing.T, b []byte) []byte {
	t.Helper()
	var buf bytes.Buffer
	w := gzip.NewWriter(&buf)
	w.Write(b)
	w.Close()
	return buf.Bytes()
}

func realTar(t *testing.T) []byte {
	t.Helper()
	var buf bytes.Buffer
	tw := tar.NewWriter(&buf)
	for name, body := range map[string]string{"public_html/index.php": "<?php echo 1;", "public_html/a.txt": strings.Repeat("x", 5000)} {
		tw.WriteHeader(&tar.Header{Name: name, Mode: 0o644, Size: int64(len(body)), Typeflag: tar.TypeReg})
		tw.Write([]byte(body))
	}
	tw.Close()
	return buf.Bytes()
}

// writeBackup stores an unencrypted site backup made of real archives by hand and returns its id.
func writeBackup(t *testing.T, base, domain string, files []byte, dump []byte) string {
	t.Helper()
	id := "20261209T120000Z-abc123"
	dir := filepath.Join(base, "var/backups/nimvor/sites", domain, id)
	if err := os.MkdirAll(dir, 0o700); err != nil {
		t.Fatal(err)
	}
	m := Manifest{Version: 1, ID: id, Kind: "site", Domain: domain, CreatedAt: time.Now().UTC(), Local: true}
	add := func(name, kind, db string, content []byte) {
		os.WriteFile(filepath.Join(dir, name), content, 0o600)
		sum := sha256.Sum256(content)
		m.Files = append(m.Files, FileEntry{Name: name, Kind: kind, Database: db, Size: int64(len(content)), SHA256: hex.EncodeToString(sum[:])})
	}
	add("files.tar.gz", "files", "", files)
	add("db-shop.sql.gz", "database", "shop", dump)
	b, _ := json.Marshal(m)
	os.WriteFile(filepath.Join(dir, "manifest.json"), b, 0o600)
	return id
}

func TestDrillReadsEveryPartAndPassesAHealthyBackup(t *testing.T) {
	h, s := siteHost(t)
	dump := gz(t, []byte("-- MariaDB dump\nCREATE TABLE a (id int);\nINSERT INTO a VALUES (1);\n-- Dump completed on 2026-12-09\n"))
	id := writeBackup(t, h.Base, "example.com", gz(t, realTar(t)), dump)
	var log bytes.Buffer
	res, err := s.Drill(context.Background(), "example.com", id, nil, false, &log)
	if err != nil {
		t.Fatal(err)
	}
	if res["ok"] != true {
		t.Fatalf("healthy backup failed the drill: %+v\n%s", res, log.String())
	}
	parts := res["parts"].([]DrillPart)
	if len(parts) != 2 || !strings.Contains(parts[0].Detail, "2 entries") || !strings.Contains(parts[1].Detail, "complete") {
		t.Errorf("parts = %+v", parts)
	}
}

func TestDrillFailsACutShortDumpADamagedArchiveAndABadChecksum(t *testing.T) {
	h, s := siteHost(t)
	good := gz(t, []byte("CREATE TABLE a (id int);\n-- Dump completed on x\n"))
	cases := map[string]struct {
		files, dump []byte
		want        string
	}{
		"dump cut short": {gz(t, realTar(t)), gz(t, []byte("CREATE TABLE a (id int);\nINSERT INTO a VALUES (1")), "cut short"},
		"empty archive":  {gz(t, nil), good, "empty"},
		// Where the cut falls depends on the tar headers the Go version writes: inside a file ("to its end") or between entries ("cut off").
		"truncated tar": {gz(t, realTar(t)[:700]), good, "cut off|to its end"},
	}
	n := 0
	for name, c := range cases {
		n++
		dom := "d" + string(rune('a'+n)) + ".example.com"
		id := writeBackup(t, h.Base, dom, c.files, c.dump)
		var log bytes.Buffer
		res, err := s.Drill(context.Background(), dom, id, nil, false, &log)
		if err != nil {
			t.Fatalf("%s: %v", name, err)
		}
		found := false
		for _, w := range strings.Split(c.want, "|") {
			found = found || strings.Contains(log.String(), w)
		}
		if res["ok"] != false || !found {
			t.Errorf("%s: want a failure mentioning %q, got %+v\n%s", name, c.want, res, log.String())
		}
	}

	// A file changed after the backup fails its checksum before anything is read.
	id := writeBackup(t, h.Base, "sum.example.com", gz(t, realTar(t)), good)
	p := filepath.Join(h.Base, "var/backups/nimvor/sites/sum.example.com", id, "db-shop.sql.gz")
	b, _ := os.ReadFile(p)
	b[len(b)-9] ^= 1
	os.WriteFile(p, b, 0o600)
	var log bytes.Buffer
	res, _ := s.Drill(context.Background(), "sum.example.com", id, nil, false, &log)
	if res["ok"] != false || !strings.Contains(log.String(), "checksum") {
		t.Errorf("a changed file passed: %+v\n%s", res, log.String())
	}
}

func TestDrillNeverWritesToTheHost(t *testing.T) {
	h, s := siteHost(t)
	id := writeBackup(t, h.Base, "ro.example.com", gz(t, realTar(t)), gz(t, []byte("CREATE TABLE a (id int);\n-- Dump completed\n")))
	before := len(h.Runner.Calls)
	var log bytes.Buffer
	if _, err := s.Drill(context.Background(), "ro.example.com", id, nil, false, &log); err != nil {
		t.Fatal(err)
	}
	if len(h.Runner.Calls) != before {
		t.Errorf("the drill ran commands: %v", h.Runner.Calls[before:])
	}
	if _, err := os.Stat(filepath.Join(h.Base, "home/nimvor/example.com/public_html/index.php")); err == nil {
		t.Error("the drill wrote website files")
	}
}

// The local copy is healthy, so only a check of the remote copy can see that what is stored off the server is not.
func TestRemoteOnlyDrillChecksTheCopyOffTheServer(t *testing.T) {
	h, s := siteHost(t)
	f, srv := newFakeS3(t)
	remote := &Remote{Endpoint: srv.URL, Bucket: "bucket-1", AccessKey: "AK", SecretKey: "SK", PathStyle: true, Prefix: "srv1"}
	if err := remote.Validate(); err != nil {
		t.Fatal(err)
	}
	dump := gz(t, []byte("-- MariaDB dump\nCREATE TABLE a (id int);\nINSERT INTO a VALUES (1);\n-- Dump completed on 2026-12-09\n"))
	files := gz(t, realTar(t))
	id := writeBackup(t, h.Base, "remote.example.com", files, dump)
	dir := filepath.Join(h.Base, "var/backups/nimvor/sites/remote.example.com", id)
	var m Manifest
	raw, _ := os.ReadFile(filepath.Join(dir, "manifest.json"))
	json.Unmarshal(raw, &m)
	m.Remote = &RemoteRef{Key: "sites/remote.example.com/" + id}
	raw, _ = json.Marshal(m)
	os.WriteFile(filepath.Join(dir, "manifest.json"), raw, 0o600)
	var log bytes.Buffer
	ctx := context.Background()

	// Nothing was uploaded: the local copy is fine but the remote one is not there.
	res, err := s.Drill(ctx, "remote.example.com", id, remote, true, &log)
	if err != nil {
		t.Fatal(err)
	}
	if res["ok"] == true {
		t.Fatalf("a missing remote copy passed: %+v", res)
	}
	if res, _ := s.Drill(ctx, "remote.example.com", id, nil, false, &log); res["ok"] != true {
		t.Fatalf("the local copy should pass: %+v", res)
	}

	f.objects[m.Remote.Key+"/files.tar.gz"] = files
	f.objects[m.Remote.Key+"/db-shop.sql.gz"] = dump
	res, err = s.Drill(ctx, "remote.example.com", id, remote, true, &log)
	if err != nil || res["ok"] != true || res["remote_only"] != true {
		t.Fatalf("a good remote copy: %v %+v\n%s", err, res, log.String())
	}
	if _, err := os.Stat(filepath.Join(dir, "files.tar.gz.remote-check")); err == nil {
		t.Fatal("the downloaded copy was left behind")
	}

	// The remote copy is damaged (same size); the intact local one must not hide it.
	bad := append([]byte(nil), files...)
	bad[len(bad)/2] ^= 0xff
	f.objects[m.Remote.Key+"/files.tar.gz"] = bad
	res, err = s.Drill(ctx, "remote.example.com", id, remote, true, &log)
	if err != nil || res["ok"] == true {
		t.Fatalf("a damaged remote copy passed: %v %+v", err, res)
	}
	if res, _ := s.Drill(ctx, "remote.example.com", id, remote, false, &log); res["ok"] != true {
		t.Fatalf("the normal drill (local copy) should still pass: %+v", res)
	}
	if _, err := s.Drill(ctx, "remote.example.com", id, nil, true, &log); err == nil {
		t.Fatal("remote-only without a remote was accepted")
	}
}
