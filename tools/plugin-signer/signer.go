// Package main is the NimVor plugin signer: a small program for the maintainer's own computer. It shows the plugins the reviewers
// approved on the plugin store site, and signs the catalog with the secret key after the maintainer confirms. The secret key is read
// from a file on this computer and never sent anywhere; only the finished signature goes to the site.
package main

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"crypto/ed25519"
	"crypto/sha256"
	"crypto/subtle"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"path"
	"regexp"
	"sort"
	"strings"
	"time"
)

// Limits that match the site's: an archive is at most 5 MB packed and 20 MB unpacked.
const (
	maxArchive  = 5 << 20
	maxUnpacked = 20 << 20
	maxFiles    = 500
)

var (
	namePattern    = regexp.MustCompile(`^[a-z][a-z0-9-]{1,39}$`)
	versionPattern = regexp.MustCompile(`^\d+\.\d+\.\d+$`)
	siteLocal      = regexp.MustCompile(`^http://(127\.0\.0\.1|localhost)(:\d+)?$`)
	siteHTTPS      = regexp.MustCompile(`^https://[a-z0-9.-]+(:\d+)?$`)
)

// Plugin is one approved submission as the site lists it for the signer.
type Plugin struct {
	ID          int    `json:"id"`
	Name        string `json:"name"`
	Version     string `json:"version"`
	Title       string `json:"title"`
	Description string `json:"description"`
	Author      string `json:"author"`
	License     string `json:"license"`
	Homepage    string `json:"homepage"`
	MinNimvor   string `json:"min_nimvor"`
	Download    string `json:"download"`
	SHA256      string `json:"sha256"`
	Size        int    `json:"size"`
	Listed      bool   `json:"listed"`
	Changelog   string `json:"changelog,omitempty"`
	// Entry is the exact catalog entry the site wants for this plugin (the store fields included). It is copied into the catalog as it is, so a
	// field the site adds later needs no change here; the site refuses a catalog whose entry differs from the approved one.
	Entry json.RawMessage `json:"entry,omitempty"`
}

// Entry is a plugin as it is written in the signed catalog (the field names panels read).
type Entry struct {
	Name        string `json:"name"`
	Title       string `json:"title"`
	Version     string `json:"version"`
	Description string `json:"description"`
	Author      string `json:"author"`
	License     string `json:"license"`
	Homepage    string `json:"homepage"`
	MinNimvor   string `json:"min_nimvor"`
	Download    string `json:"download"`
	SHA256      string `json:"sha256"`
	Size        int    `json:"size"`
}

// Checked is a plugin whose archive was downloaded and compared with what the reviewers approved.
type Checked struct {
	Plugin
	Files []string `json:"files"`
	Bytes []byte   `json:"-"`
}

// CleanSite returns the site address to use, or an error. Only https is accepted; plain http only for this computer's own address.
func CleanSite(s string) (string, error) {
	s = strings.TrimRight(strings.TrimSpace(s), "/")
	if s == "" {
		s = "https://nimvor.com"
	}
	if siteHTTPS.MatchString(strings.ToLower(s)) || siteLocal.MatchString(strings.ToLower(s)) {
		return s, nil
	}
	return "", errors.New("the site address must be an https:// address")
}

// LoadKey reads a secret key file: 128 hexadecimal characters (the 64 bytes libsodium and Go both use), one line.
func LoadKey(b []byte) (ed25519.PrivateKey, error) {
	raw, err := hex.DecodeString(strings.TrimSpace(string(b)))
	if err != nil || len(raw) != ed25519.PrivateKeySize {
		return nil, errors.New("the secret key file is not valid (it should hold one line of 128 hexadecimal characters)")
	}
	k := ed25519.PrivateKey(raw)
	// The last 32 bytes are the public key; a file where they do not belong to the seed is damaged.
	if !bytes.Equal(ed25519.NewKeyFromSeed(k.Seed()).Public().(ed25519.PublicKey), k.Public().(ed25519.PublicKey)) {
		return nil, errors.New("the secret key file is damaged")
	}
	return k, nil
}

// Client talks to the plugin store site with the signer's bearer token.
type Client struct {
	Site  string
	Token string
	HTTP  *http.Client
}

func (c *Client) do(method, p string, body []byte, limit int64) (int, []byte, error) {
	var rd io.Reader
	if body != nil {
		rd = bytes.NewReader(body)
	}
	req, err := http.NewRequest(method, c.Site+p, rd)
	if err != nil {
		return 0, nil, err
	}
	req.Header.Set("Authorization", "Bearer "+c.Token)
	req.Header.Set("User-Agent", "NimVor plugin signer")
	if body != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	h := c.HTTP
	if h == nil {
		h = &http.Client{Timeout: 60 * time.Second}
	}
	res, err := h.Do(req)
	if err != nil {
		return 0, nil, fmt.Errorf("the site could not be reached: %w", err)
	}
	defer res.Body.Close()
	out, err := io.ReadAll(io.LimitReader(res.Body, limit+1))
	if err != nil {
		return res.StatusCode, nil, err
	}
	if int64(len(out)) > limit {
		return res.StatusCode, nil, errors.New("the site's answer is larger than expected")
	}
	return res.StatusCode, out, nil
}

// Approved fetches the approved list and every newest archive, and checks size, checksum and the plugin.json inside each.
func (c *Client) Approved() ([]Checked, error) {
	code, body, err := c.do("GET", "/api/v1/plugins/approved", nil, 4<<20)
	if err != nil {
		return nil, err
	}
	if code == 403 {
		return nil, errors.New("the site refused the signer token (HTTP 403): check PLUGIN_SIGNER_TOKEN on the site and here")
	}
	var list struct {
		Plugins []Plugin `json:"plugins"`
	}
	if code != 200 || json.Unmarshal(body, &list) != nil {
		return nil, fmt.Errorf("the site did not give the approved list (HTTP %d)", code)
	}
	// One entry per plugin: its newest approved version.
	latest := map[string]Plugin{}
	for _, p := range list.Plugins {
		if !namePattern.MatchString(p.Name) || !versionPattern.MatchString(p.Version) {
			return nil, fmt.Errorf("the site listed a plugin with an invalid name or version (%q %q)", p.Name, p.Version)
		}
		if cur, ok := latest[p.Name]; !ok || CompareVersions(p.Version, cur.Version) > 0 {
			latest[p.Name] = p
		}
	}
	names := make([]string, 0, len(latest))
	for n := range latest {
		names = append(names, n)
	}
	sort.Strings(names)
	out := []Checked{}
	for _, n := range names {
		p := latest[n]
		code, data, err := c.do("GET", fmt.Sprintf("/api/v1/plugins/archive/%d", p.ID), nil, maxArchive)
		if err != nil {
			return nil, fmt.Errorf("%s %s: %w", p.Name, p.Version, err)
		}
		files, err := Inspect(p, code, data)
		if err != nil {
			return nil, err
		}
		out = append(out, Checked{Plugin: p, Files: files, Bytes: data})
	}
	return out, nil
}

// Inspect checks a downloaded archive against its approved record and returns its file list.
func Inspect(p Plugin, code int, data []byte) ([]string, error) {
	sum := sha256.Sum256(data)
	if code != 200 || hex.EncodeToString(sum[:]) != strings.ToLower(p.SHA256) || len(data) != p.Size {
		return nil, fmt.Errorf("%s %s: the archive the site holds does not match the approved checksum (HTTP %d). Nothing was signed", p.Name, p.Version, code)
	}
	files, manifest, err := ReadArchive(data)
	if err != nil {
		return nil, fmt.Errorf("%s %s: the archive cannot be read: %w", p.Name, p.Version, err)
	}
	var m struct {
		Name    string `json:"name"`
		Version string `json:"version"`
	}
	if json.Unmarshal(manifest, &m) != nil || m.Name != p.Name || m.Version != p.Version {
		return nil, fmt.Errorf("%s %s: the plugin.json inside the archive does not say this name and version. Nothing was signed", p.Name, p.Version)
	}
	return files, nil
}

// ReadArchive lists the files of a .tar.gz plugin and returns its plugin.json. It reads only; nothing is written to disk.
func ReadArchive(data []byte) (files []string, manifest []byte, err error) {
	zr, err := gzip.NewReader(bytes.NewReader(data))
	if err != nil {
		return nil, nil, errors.New("not a .tar.gz file")
	}
	tr := tar.NewReader(io.LimitReader(zr, maxUnpacked+1))
	var total int64
	for {
		h, err := tr.Next()
		if err == io.EOF {
			break
		}
		if err != nil {
			return nil, nil, err
		}
		if len(files) >= maxFiles {
			return nil, nil, errors.New("too many files")
		}
		name := strings.TrimPrefix(h.Name, "./")
		if strings.HasPrefix(name, "/") || strings.Contains(name, "..") {
			return nil, nil, fmt.Errorf("unsafe name %q", h.Name)
		}
		switch h.Typeflag {
		case tar.TypeDir:
			continue
		case tar.TypeReg:
		default:
			return nil, nil, fmt.Errorf("%q is not a plain file or folder", h.Name)
		}
		total += h.Size
		if total > maxUnpacked {
			return nil, nil, errors.New("larger than 20 MB unpacked")
		}
		files = append(files, name)
		parts := strings.Split(name, "/")
		if (len(parts) == 1 || len(parts) == 2) && parts[len(parts)-1] == "plugin.json" && manifest == nil {
			manifest, err = io.ReadAll(io.LimitReader(tr, 1<<20))
			if err != nil {
				return nil, nil, err
			}
		}
	}
	if manifest == nil {
		return nil, nil, errors.New("no plugin.json")
	}
	sort.Strings(files)
	return files, manifest, nil
}

// CompareVersions compares two X.Y.Z versions: -1, 0 or 1.
func CompareVersions(a, b string) int {
	pa, pb := strings.Split(a, "."), strings.Split(b, ".")
	for i := 0; i < 3; i++ {
		var x, y int
		if i < len(pa) {
			fmt.Sscanf(pa[i], "%d", &x)
		}
		if i < len(pb) {
			fmt.Sscanf(pb[i], "%d", &y)
		}
		if x != y {
			if x < y {
				return -1
			}
			return 1
		}
	}
	return 0
}

// BuildCatalog makes the catalog document for the checked plugins (the same shape the command-line tool writes).
func BuildCatalog(list []Checked) ([]byte, error) {
	entries := make([]any, 0, len(list))
	for _, c := range list {
		if len(c.Entry) > 0 {
			var e map[string]any
			dec := json.NewDecoder(bytes.NewReader(c.Entry))
			dec.UseNumber() // numbers (the price) are written back exactly as the site wrote them
			if err := dec.Decode(&e); err != nil || e["sha256"] != c.SHA256 || e["name"] != c.Name || e["version"] != c.Version {
				return nil, fmt.Errorf("%s %s: the entry the site gave does not match the plugin it describes. Nothing was signed", c.Name, c.Version)
			}
			entries = append(entries, e)
			continue
		}
		entries = append(entries, Entry{Name: c.Name, Title: c.Title, Version: c.Version, Description: c.Description, Author: c.Author, License: c.License,
			Homepage: c.Homepage, MinNimvor: c.MinNimvor, Download: c.Download, SHA256: c.SHA256, Size: c.Size})
	}
	var buf bytes.Buffer
	enc := json.NewEncoder(&buf)
	enc.SetEscapeHTML(false)
	enc.SetIndent("", "    ")
	if err := enc.Encode(map[string]any{"version": 1, "plugins": entries}); err != nil {
		return nil, err
	}
	return buf.Bytes(), nil
}

// Sign returns the detached Ed25519 signature of the catalog in base64, the form panels and the site check.
func Sign(key ed25519.PrivateKey, catalog []byte) string {
	return base64.StdEncoding.EncodeToString(ed25519.Sign(key, catalog))
}

// Publish posts the signed catalog to the site. It returns the problems the site found, if it refused.
func (c *Client) Publish(catalog []byte, signature string) error {
	body, _ := json.Marshal(map[string]string{"catalog": string(catalog), "signature": signature})
	code, res, err := c.do("POST", "/api/v1/plugins/catalog", body, 1<<20)
	if err != nil {
		return err
	}
	var r struct {
		OK       bool     `json:"ok"`
		Problems []string `json:"problems"`
	}
	_ = json.Unmarshal(res, &r)
	if code != 200 || !r.OK {
		msg := strings.Join(r.Problems, " ")
		if msg == "" {
			msg = strings.TrimSpace(string(res))
		}
		return fmt.Errorf("the site refused the catalog (HTTP %d): %s", code, msg)
	}
	return nil
}

// SafeFile returns a plain file name for an archive download.
func SafeFile(p Plugin) string { return path.Base(p.Name + "-" + p.Version + ".tar.gz") }

// ConstantEqual compares two secrets without leaking where they differ.
func ConstantEqual(a, b string) bool { return subtle.ConstantTimeCompare([]byte(a), []byte(b)) == 1 }

// hostOK tells whether a Host header is this program's own local address (a defence against DNS rebinding).
func hostOK(host string) bool {
	u, err := url.Parse("http://" + host)
	if err != nil {
		return false
	}
	h := u.Hostname()
	return h == "127.0.0.1" || h == "localhost"
}
