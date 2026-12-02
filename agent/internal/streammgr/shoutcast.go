package streammgr

import (
	"archive/tar"
	"compress/gzip"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"path"
	"strings"
	"sync"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// mu serialises changes to the streams.
var mu sync.Mutex

// SHOUTcast DNAS is proprietary software that Nullsoft/Radionomy publish for download only. NimVor fetches the
// archive over HTTPS from their own hosts, unpacks only the server program, and records the SHA-256 of what it
// installed, since no checksum is published to compare with.
var (
	shoutcastURL   = "https://download.nullsoft.com/shoutcast/tools/sc_serv2_linux_x64-latest.tar.gz"
	shoutcastHosts = []string{"download.nullsoft.com", "www.shoutcast.com", "shoutcast.com"}
)

const maxDownload = 64 << 20

func allowedHost(h string) bool {
	for _, a := range shoutcastHosts {
		if h == a {
			return true
		}
	}
	return false
}

// fetch downloads rawURL (HTTPS, an allowed host, redirects included) into memory, at most maxDownload bytes.
func fetch(ctx context.Context, rawURL string, client *http.Client) ([]byte, error) {
	u, err := url.Parse(rawURL)
	if err != nil || u.Scheme != "https" || !allowedHost(u.Hostname()) {
		return nil, errors.New("the download address is not an https address of shoutcast.com")
	}
	if client == nil {
		client = &http.Client{Timeout: 3 * time.Minute}
	}
	c := *client
	c.CheckRedirect = func(req *http.Request, via []*http.Request) error {
		if len(via) > 3 || req.URL.Scheme != "https" || !allowedHost(req.URL.Hostname()) {
			return errors.New("redirected away from shoutcast.com")
		}
		return nil
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, rawURL, nil)
	if err != nil {
		return nil, err
	}
	resp, err := c.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("the server answered %s", resp.Status)
	}
	b, err := io.ReadAll(io.LimitReader(resp.Body, maxDownload+1))
	if err != nil {
		return nil, err
	}
	if len(b) > maxDownload {
		return nil, errors.New("the archive is larger than expected")
	}
	return b, nil
}

// extractServer returns the sc_serv program from a .tar.gz, ignoring every other entry.
func extractServer(archive []byte) ([]byte, error) {
	gz, err := gzip.NewReader(strings.NewReader(string(archive)))
	if err != nil {
		return nil, errors.New("not a gzip archive")
	}
	tr := tar.NewReader(gz)
	for {
		h, err := tr.Next()
		if err == io.EOF {
			return nil, errors.New("the archive holds no sc_serv program")
		}
		if err != nil {
			return nil, errors.New("the archive is damaged")
		}
		if h.Typeflag != tar.TypeReg || path.Base(h.Name) != "sc_serv" {
			continue
		}
		if h.Size <= 0 || h.Size > maxDownload {
			return nil, errors.New("sc_serv has an unexpected size")
		}
		b, err := io.ReadAll(io.LimitReader(tr, maxDownload+1))
		if err != nil || int64(len(b)) != h.Size {
			return nil, errors.New("the archive is damaged")
		}
		return b, nil
	}
}

var httpClient *http.Client // tests replace it

func installShoutcast(ctx context.Context, env *host.Env) (any, error) {
	mu.Lock()
	defer mu.Unlock()
	if env.Cfg.SimulateCommands {
		return map[string]any{"installed": true, "simulated": true}, nil
	}
	archive, err := fetch(ctx, shoutcastURL, httpClient)
	if err != nil {
		return nil, actions.Failed("SHOUTcast could not be downloaded from shoutcast.com. Nothing was changed.", err.Error())
	}
	bin, err := extractServer(archive)
	if err != nil {
		return nil, actions.Failed("The download is not a SHOUTcast server archive. Nothing was changed.", err.Error())
	}
	sum := sha256.Sum256(bin)
	set := env.Changes("shoutcast-install")
	set.Mkdir(shoutDir, 0o755, agentfs.RootOwner)
	set.Write(shoutBin, bin, 0o755, agentfs.RootOwner)
	if _, err := set.Apply(); err != nil {
		return nil, host.FailWithValidation("SHOUTcast was not installed", err)
	}
	return map[string]any{"installed": true, "sha256": hex.EncodeToString(sum[:]), "path": shoutBin}, nil
}
