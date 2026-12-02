package streammgr

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func setup(t *testing.T) (*testhost.Host, *actions.Registry) {
	t.Helper()
	h := testhost.New(t)
	os.MkdirAll(filepath.Join(h.Base, "usr/bin"), 0o755)
	os.MkdirAll(filepath.Join(h.Base, "usr/share/icecast2/web"), 0o755)
	os.WriteFile(filepath.Join(h.Base, "usr/bin/icecast2"), nil, 0o755)
	os.WriteFile(filepath.Join(h.Base, "etc/hostname"), []byte("radio.example.net\n"), 0o644)
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	return h, r
}

func call(t *testing.T, r *actions.Registry, name string, params any) (map[string]any, error) {
	t.Helper()
	a, err := r.Lookup(name)
	if err != nil {
		t.Fatalf("no action %s", name)
	}
	b, _ := json.Marshal(params)
	res, err := a.Handler(context.Background(), b)
	if err != nil {
		return nil, err
	}
	out, _ := json.Marshal(res)
	var m map[string]any
	_ = json.Unmarshal(out, &m)
	return m, nil
}

func code(err error) string {
	var ae *actions.Error
	if errors.As(err, &ae) {
		return ae.Code
	}
	return ""
}

func TestCreateIcecastStream(t *testing.T) {
	h, r := setup(t)
	h.Env.Cfg.SimulateCommands = true
	res, err := call(t, r, "streams.create", map[string]any{"kind": "icecast", "user": "example", "name": "Radio One", "max_listeners": 50})
	if err != nil {
		t.Fatal(err)
	}
	id := res["id"].(string)
	if !idRe.MatchString(id) || !strings.HasPrefix(id, "ic-") || res["port"].(float64) != PortFirst || res["ports"] != "8100" {
		t.Fatalf("%v", res)
	}
	conf := h.Read("/etc/nimvor-streams/" + id + ".xml")
	for _, want := range []string{"Managed by NimVor", "<clients>50</clients>", "<port>8100</port>", "<hostname>radio.example.net</hostname>",
		"<logdir>/var/lib/nimvor-streams/" + id + "/logs</logdir>", "<basedir>/usr/share/icecast2</basedir>", "<chroot>0</chroot>"} {
		if !strings.Contains(conf, want) {
			t.Errorf("config lacks %q:\n%s", want, conf)
		}
	}
	unit := h.Read("/etc/systemd/system/nimvor-stream-" + id + ".service")
	for _, want := range []string{"User=example", "ExecStart=/usr/bin/icecast2 -c /etc/nimvor-streams/" + id + ".xml", "NoNewPrivileges=yes", "ReadWritePaths=/var/lib/nimvor-streams/" + id} {
		if !strings.Contains(unit, want) {
			t.Errorf("unit lacks %q:\n%s", want, unit)
		}
	}
	// The passwords are in the configuration file and in the state, never in the status.
	secrets, err := call(t, r, "streams.secrets", map[string]any{"id": id})
	if err != nil {
		t.Fatal(err)
	}
	src, adm := secrets["source_password"].(string), secrets["admin_password"].(string)
	if len(src) != 24 || len(adm) != 24 || src == adm || !strings.Contains(conf, src) || !strings.Contains(conf, adm) {
		t.Fatalf("secrets %v", secrets)
	}
	status, _ := call(t, r, "streams.status", nil)
	if b, _ := json.Marshal(status); strings.Contains(string(b), src) || strings.Contains(string(b), adm) {
		t.Error("the status shows a password")
	}
	if status["icecast_installed"] != true || status["shoutcast_installed"] != false || len(status["streams"].([]any)) != 1 {
		t.Errorf("status %v", status)
	}

	// Second stream: next port pair. With the ceiling at two, a third for the same account is refused.
	old := MaxPerAccount
	MaxPerAccount = 2
	t.Cleanup(func() { MaxPerAccount = old })
	res2, err := call(t, r, "streams.create", map[string]any{"kind": "icecast", "user": "example", "name": "Two"})
	if err != nil || res2["port"].(float64) != PortFirst+2 {
		t.Fatalf("%v %v", res2, err)
	}
	if _, err := call(t, r, "streams.create", map[string]any{"kind": "icecast", "user": "example", "name": "Three"}); code(err) != "conflict" {
		t.Fatalf("third stream: %v", err)
	}
}

func TestCreateChecksItsInput(t *testing.T) {
	h, r := setup(t)
	h.Env.Cfg.SimulateCommands = true
	for name, p := range map[string]map[string]any{
		"unknown kind":   {"kind": "winamp", "user": "example", "name": "x"},
		"bad user":       {"kind": "icecast", "user": "Root!", "name": "x"},
		"system account": {"kind": "icecast", "user": "www-data", "name": "x"},
		"markup name":    {"kind": "icecast", "user": "example", "name": "<b>x"},
		"empty name":     {"kind": "icecast", "user": "example", "name": ""},
		"listeners":      {"kind": "icecast", "user": "example", "name": "x", "max_listeners": 0},
	} {
		if _, err := call(t, r, "streams.create", p); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
	// Not installed.
	os.Remove(filepath.Join(h.Base, "usr/bin/icecast2"))
	if _, err := call(t, r, "streams.create", map[string]any{"kind": "icecast", "user": "example", "name": "x"}); code(err) != "conflict" {
		t.Errorf("without Icecast: %v", err)
	}
	if _, err := call(t, r, "streams.create", map[string]any{"kind": "shoutcast", "user": "example", "name": "x"}); code(err) != "conflict" {
		t.Errorf("without SHOUTcast: %v", err)
	}
}

func TestShoutcastStream(t *testing.T) {
	h, r := setup(t)
	h.Env.Cfg.SimulateCommands = true
	os.MkdirAll(filepath.Join(h.Base, "opt/nimvor-shoutcast"), 0o755)
	os.WriteFile(filepath.Join(h.Base, "opt/nimvor-shoutcast/sc_serv"), nil, 0o755)
	res, err := call(t, r, "streams.create", map[string]any{"kind": "shoutcast", "user": "example", "name": "SC"})
	if err != nil {
		t.Fatal(err)
	}
	id := res["id"].(string)
	if !strings.HasPrefix(id, "sc-") || res["ports"] != "8100:8101" {
		t.Fatalf("%v", res)
	}
	conf := h.Read("/etc/nimvor-streams/" + id + ".conf")
	for _, want := range []string{"portbase=8100", "maxuser=100", "logfile=/var/lib/nimvor-streams/" + id + "/sc_serv.log", "publicserver=never"} {
		if !strings.Contains(conf, want) {
			t.Errorf("config lacks %q:\n%s", want, conf)
		}
	}
	// A SHOUTcast stream reserves two ports: the next stream skips the pair.
	res2, _ := call(t, r, "streams.create", map[string]any{"kind": "icecast", "user": "example", "name": "IC"})
	if res2["port"].(float64) != PortFirst+2 {
		t.Errorf("second port %v", res2["port"])
	}
}

func TestUpdateControlAndRemove(t *testing.T) {
	h, r := setup(t)
	h.Env.Cfg.SimulateCommands = true
	res, _ := call(t, r, "streams.create", map[string]any{"kind": "icecast", "user": "example", "name": "R"})
	id := res["id"].(string)
	before, _ := call(t, r, "streams.secrets", map[string]any{"id": id})
	if _, err := call(t, r, "streams.update", map[string]any{"id": id}); err == nil {
		t.Error("update without a change accepted")
	}
	if _, err := call(t, r, "streams.update", map[string]any{"id": id, "max_listeners": 0}); err == nil {
		t.Error("zero listeners accepted")
	}
	if _, err := call(t, r, "streams.update", map[string]any{"id": id, "max_listeners": 7, "rotate_passwords": true}); err != nil {
		t.Fatal(err)
	}
	after, _ := call(t, r, "streams.secrets", map[string]any{"id": id})
	if after["source_password"] == before["source_password"] || after["admin_password"] == before["admin_password"] {
		t.Error("passwords not rotated")
	}
	conf := h.Read("/etc/nimvor-streams/" + id + ".xml")
	if !strings.Contains(conf, "<clients>7</clients>") || !strings.Contains(conf, after["source_password"].(string)) || strings.Contains(conf, before["source_password"].(string)) {
		t.Errorf("config not rewritten:\n%s", conf)
	}
	for _, a := range []string{"start", "stop", "restart"} {
		if _, err := call(t, r, "streams.control", map[string]any{"id": id, "action": a}); err != nil {
			t.Errorf("%s: %v", a, err)
		}
	}
	if _, err := call(t, r, "streams.control", map[string]any{"id": id, "action": "reload"}); err == nil {
		t.Error("unknown control accepted")
	}
	for _, bad := range []string{"../etc/passwd", "ic-xyz", ""} {
		if _, err := call(t, r, "streams.secrets", map[string]any{"id": bad}); err == nil {
			t.Errorf("id %q accepted", bad)
		}
	}
	if _, err := call(t, r, "streams.remove", map[string]any{"id": id}); err != nil {
		t.Fatal(err)
	}
	for _, p := range []string{"/etc/nimvor-streams/" + id + ".xml", "/etc/systemd/system/nimvor-stream-" + id + ".service"} {
		if h.Exists(p) {
			t.Errorf("%s was not removed", p)
		}
	}
	if status, _ := call(t, r, "streams.status", nil); len(status["streams"].([]any)) != 0 {
		t.Error("the stream is still listed")
	}
	if _, err := call(t, r, "streams.remove", map[string]any{"id": id}); code(err) != "not_found" {
		t.Errorf("second removal: %v", err)
	}
}

func tarball(t *testing.T, files map[string]string) []byte {
	t.Helper()
	var buf bytes.Buffer
	gz := gzip.NewWriter(&buf)
	tw := tar.NewWriter(gz)
	for name, body := range files {
		_ = tw.WriteHeader(&tar.Header{Name: name, Mode: 0o755, Size: int64(len(body)), Typeflag: tar.TypeReg})
		_, _ = tw.Write([]byte(body))
	}
	tw.Close()
	gz.Close()
	return buf.Bytes()
}

func TestShoutcastDownloadIsConfinedAndUnpackedNarrowly(t *testing.T) {
	// Only sc_serv comes out, whatever else (or wherever) the archive holds.
	got, err := extractServer(tarball(t, map[string]string{"../../evil": "x", "doc/readme.txt": "r", "sc_serv2/sc_serv": "BINARY"}))
	if err != nil || string(got) != "BINARY" {
		t.Fatalf("%q %v", got, err)
	}
	if _, err := extractServer(tarball(t, map[string]string{"readme": "r"})); err == nil {
		t.Error("an archive without sc_serv accepted")
	}
	if _, err := extractServer([]byte("not gzip")); err == nil {
		t.Error("garbage accepted")
	}
	for _, u := range []string{"http://download.nullsoft.com/x.tar.gz", "https://evil.example/x.tar.gz", "https://download.nullsoft.com.evil.example/x", "ftp://shoutcast.com/x"} {
		if _, err := fetch(context.Background(), u, nil); err == nil {
			t.Errorf("%s accepted", u)
		}
	}
	// Licence confirmation is required.
	_, r := setup(t)
	if _, err := call(t, r, "streams.install_shoutcast", map[string]any{}); err == nil {
		t.Error("installed without confirming the licence")
	}
}
