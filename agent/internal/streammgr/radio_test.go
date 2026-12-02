package streammgr

import (
	"context"
	"encoding/json"
	"errors"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
)

// serve answers on a free loopback port and returns the port.
func serve(t *testing.T, h http.Handler) int {
	t.Helper()
	srv := httptest.NewServer(h)
	t.Cleanup(srv.Close)
	_, p, _ := net.SplitHostPort(srv.Listener.Addr().String())
	n, _ := strconv.Atoi(p)
	return n
}

func TestIcecastStatsAreReadFromTheServer(t *testing.T) {
	// testdata/icecast-stats.xml is what a real Icecast 2.4.4 answered with one broadcaster and one listener.
	xmlDoc, err := os.ReadFile("testdata/icecast-stats.xml")
	if err != nil {
		t.Fatal(err)
	}
	port := serve(t, http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if u, p, ok := r.BasicAuth(); !ok || u != "admin" || p != "adm-pw" || r.URL.Path != "/admin/stats.xml" {
			http.Error(w, "no", http.StatusUnauthorized)
			return
		}
		_, _ = w.Write(xmlDoc)
	}))
	s := Stream{ID: "ic-00000001", Kind: Icecast, Port: port, Mount: "/live", AdminPassword: "adm-pw"}
	st := collect(context.Background(), s)
	if !st.Reachable || !st.Online || st.Listeners != 1 || st.Peak != 1 || st.Bitrate != 128 || st.StreamStart == "" || st.ServerStart == "" || st.Error != "" {
		t.Fatalf("%+v", st)
	}
	for _, k := range []string{"online", "listeners", "peak_listeners", "bitrate", "bytes_sent"} {
		found := false
		for _, have := range st.Known {
			found = found || have == k
		}
		if !found {
			t.Errorf("%q is not reported as known: %v", k, st.Known)
		}
	}
	// Another mount is not this stream: offline, with nothing invented.
	other := collect(context.Background(), Stream{ID: "ic-00000002", Kind: Icecast, Port: port, Mount: "/other", AdminPassword: "adm-pw"})
	if !other.Reachable || other.Online || other.Listeners != 0 || len(other.Known) != 1 || other.Known[0] != "online" {
		t.Errorf("another mount: %+v", other)
	}
	// A wrong administration password is an unreachable statistics page, not a number.
	bad := collect(context.Background(), Stream{ID: "ic-00000003", Kind: Icecast, Port: port, Mount: "/live", AdminPassword: "nope"})
	if bad.Reachable || bad.Error == "" {
		t.Errorf("wrong password: %+v", bad)
	}
	// Nothing listening.
	down := collect(context.Background(), Stream{ID: "ic-00000004", Kind: Icecast, Port: 1, Mount: "/live"})
	if down.Reachable || down.Online || down.Error == "" {
		t.Errorf("down: %+v", down)
	}
}

func TestShoutcastStatsLeaveOutWhatIsNotReported(t *testing.T) {
	port := serve(t, http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write([]byte(`{"streams":[{"streampath":"/stream","currentlisteners":7,"peaklisteners":"12","bitrate":128,"streamstatus":1}]}`))
	}))
	st := collect(context.Background(), Stream{ID: "sc-00000001", Kind: Shoutcast, Port: port, Mount: "/stream"})
	if !st.Online || st.Listeners != 7 || st.Peak != 12 || st.Bitrate != 128 || st.BytesSent != 0 {
		t.Fatalf("%+v", st)
	}
	for _, k := range st.Known {
		if k == "bytes_sent" {
			t.Error("bytes_sent is claimed as known although SHOUTcast did not report it")
		}
	}
	empty := serve(t, http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { _, _ = w.Write([]byte(`{}`)) }))
	if st := collect(context.Background(), Stream{ID: "sc-00000002", Kind: Shoutcast, Port: empty}); st.Error == "" || len(st.Known) != 0 {
		t.Errorf("unreadable statistics: %+v", st)
	}
}

func TestMediaSettingsAreChecked(t *testing.T) {
	for name, c := range map[string]struct {
		kind, mount, format string
		bitrate             int
		ok                  bool
	}{
		"icecast mp3":        {Icecast, "/live", "mp3", 128, true},
		"icecast opus":       {Icecast, "/a-b_c.1", "opus", 64, true},
		"bad mount":          {Icecast, "live", "mp3", 128, false},
		"mount with dots":    {Icecast, "/../x", "mp3", 128, false},
		"mount with a space": {Icecast, "/a b", "mp3", 128, false},
		"upper case":         {Icecast, "/Live", "mp3", 128, false},
		"unknown format":     {Icecast, "/live", "wav", 128, false},
		"shoutcast ogg":      {Shoutcast, "/stream", "ogg", 128, false},
		"shoutcast aac":      {Shoutcast, "/stream", "aac", 96, true},
		"huge bitrate":       {Icecast, "/live", "mp3", 9999, false},
		"negative bitrate":   {Icecast, "/live", "mp3", -1, false},
	} {
		if err := validateMedia(c.kind, c.mount, c.format, c.bitrate); (err == nil) != c.ok {
			t.Errorf("%s: %v", name, err)
		}
	}
}

func TestCreateAndUpdateCarryTheMediaSettings(t *testing.T) {
	h, r := setup(t)
	h.Env.Cfg.SimulateCommands = true
	res, err := call(t, r, "streams.create", map[string]any{"kind": "icecast", "user": "example", "name": "Radio One", "mount": "/radio", "format": "aac", "bitrate_kbps": 96})
	if err != nil {
		t.Fatal(err)
	}
	id := res["id"].(string)
	if res["mount"] != "/radio" || res["format"] != "aac" || res["bitrate_kbps"].(float64) != 96 || len(res["token"].(string)) != 16 {
		t.Fatalf("%v", res)
	}
	conf := h.Read("/etc/nimvor-streams/" + id + ".xml")
	for _, want := range []string{"<mount-name>/radio</mount-name>", "<max-listeners>100</max-listeners>", "<stream-name>Radio One</stream-name>", "<public>0</public>"} {
		if !strings.Contains(conf, want) {
			t.Errorf("config lacks %q:\n%s", want, conf)
		}
	}
	if _, err := call(t, r, "streams.create", map[string]any{"kind": "icecast", "user": "example", "name": "Bad", "mount": "/A B"}); err == nil {
		t.Error("a bad mount was accepted")
	}
	// Defaults: /live, mp3, 128.
	def, _ := call(t, r, "streams.create", map[string]any{"kind": "icecast", "user": "example", "name": "Defaults"})
	if def["mount"] != "/live" || def["format"] != "mp3" || def["bitrate_kbps"].(float64) != 128 {
		t.Errorf("defaults: %v", def)
	}
	if _, err := call(t, r, "streams.update", map[string]any{"id": id, "name": "Renamed <&>"}); err == nil {
		t.Error("markup in the name was accepted")
	}
	up, err := call(t, r, "streams.update", map[string]any{"id": id, "name": "Renamed", "mount": "/new", "format": "mp3", "bitrate_kbps": 192})
	if err != nil {
		t.Fatal(err)
	}
	conf = h.Read("/etc/nimvor-streams/" + id + ".xml")
	if up["mount"] != "/new" || up["token"] != res["token"] || !strings.Contains(conf, "<mount-name>/new</mount-name>") || !strings.Contains(conf, "<stream-name>Renamed</stream-name>") {
		t.Errorf("update: %v\n%s", up, conf)
	}
	if _, err := call(t, r, "streams.update", map[string]any{"id": id, "format": "wav"}); err == nil {
		t.Error("an unknown format was accepted")
	}
	// SHOUTcast keeps its fixed path whatever is asked (the account's two streams are used up: remove one first).
	if _, err := call(t, r, "streams.remove", map[string]any{"id": def["id"]}); err != nil {
		t.Fatal(err)
	}
	os.MkdirAll(filepath.Join(h.Base, "opt/nimvor-shoutcast"), 0o755)
	os.WriteFile(filepath.Join(h.Base, "opt/nimvor-shoutcast/sc_serv"), nil, 0o755)
	sc, err := call(t, r, "streams.create", map[string]any{"kind": "shoutcast", "user": "example", "name": "SC", "mount": "/whatever"})
	if err != nil || sc["mount"] != "/stream" {
		t.Errorf("shoutcast: %v %v", sc, err)
	}
}

func TestProxySnippetAndInclude(t *testing.T) {
	snippet := renderProxy([]Stream{{ID: "ic-00000001", Port: 8100, Mount: "/live", Token: "0123456789abcdef"}, {ID: "sc-00000002", Port: 8102, Mount: "/stream", Token: "fedcba9876543210"}})
	for _, want := range []string{"location = /radio/0123456789abcdef {", "proxy_pass http://127.0.0.1:8100/live;", "location = /radio/fedcba9876543210 {", "proxy_pass http://127.0.0.1:8102/stream;", "proxy_buffering off;", "Managed by NimVor"} {
		if !strings.Contains(snippet, want) {
			t.Errorf("snippet lacks %q:\n%s", want, snippet)
		}
	}
	site := "server {\n    listen 8443 ssl;\n    client_max_body_size 256m;\n    location / {}\n}\n"
	out, changed, err := withInclude(site)
	if err != nil || !changed || !strings.Contains(out, "    "+proxyInclude+"\n    location / {}") {
		t.Fatalf("%v %v\n%s", err, changed, out)
	}
	if again, changed, _ := withInclude(out); changed || again != out {
		t.Error("the include was added twice")
	}
	if _, _, err := withInclude("server {}\n"); err == nil {
		t.Error("a site without the anchor line was accepted")
	}
}

func TestStreamsGetTheirHTTPSAddressWhenThePanelIsOnNginx(t *testing.T) {
	h, r := setup(t)
	h.Env.Cfg.SimulateCommands = true
	// Without the panel's Nginx site there is no address, and nothing fails.
	res, err := call(t, r, "streams.create", map[string]any{"kind": "icecast", "user": "example", "name": "A"})
	if err != nil || res["proxy_ready"] != false {
		t.Fatalf("without nginx: %v %v", res, err)
	}
	site := filepath.Join(h.Base, strings.TrimPrefix(h.Env.M.NginxAvailable, "/"), "nimvor-panel.conf")
	os.MkdirAll(filepath.Dir(site), 0o755)
	os.WriteFile(site, []byte("server {\n    client_max_body_size 256m;\n}\n"), 0o644)
	res2, err := call(t, r, "streams.create", map[string]any{"kind": "icecast", "user": "example", "name": "B"})
	if err != nil || res2["proxy_ready"] != true {
		t.Fatalf("with nginx: %v %v", res2, err)
	}
	snippet := h.Read("/etc/nginx/nimvor-streams.d/streams.conf")
	if !strings.Contains(snippet, "/radio/"+res["token"].(string)) || !strings.Contains(snippet, "/radio/"+res2["token"].(string)) {
		t.Errorf("snippet:\n%s", snippet)
	}
	if !strings.Contains(h.Read(strings.TrimPrefix(site, h.Base)), proxyInclude) {
		t.Error("the panel's site does not include the snippet")
	}
	status, _ := call(t, r, "streams.status", nil)
	if status["proxy_ready"] != true {
		t.Errorf("status %v", status)
	}
	// Removing a stream takes its address away.
	if _, err := call(t, r, "streams.remove", map[string]any{"id": res["id"]}); err != nil {
		t.Fatal(err)
	}
	if after := h.Read("/etc/nginx/nimvor-streams.d/streams.conf"); strings.Contains(after, res["token"].(string)) || !strings.Contains(after, res2["token"].(string)) {
		t.Errorf("after removal:\n%s", after)
	}
}

func TestLogsAreTheStreamsOwnAndBounded(t *testing.T) {
	h, r := setup(t)
	h.Env.Cfg.SimulateCommands = true
	res, _ := call(t, r, "streams.create", map[string]any{"kind": "icecast", "user": "example", "name": "L"})
	id := res["id"].(string)
	logs := filepath.Join(h.Base, "var/lib/nimvor-streams", id, "logs")
	os.MkdirAll(logs, 0o755)
	var b strings.Builder
	for i := 1; i <= 300; i++ {
		b.WriteString("line " + strconv.Itoa(i) + "\n")
	}
	os.WriteFile(filepath.Join(logs, "error.log"), []byte(b.String()), 0o644)
	os.WriteFile(filepath.Join(logs, "access.log"), []byte("203.0.113.9 listener\n"), 0o644)
	out, err := call(t, r, "streams.logs", map[string]any{"id": id, "lines": 3})
	if err != nil {
		t.Fatal(err)
	}
	lines := out["lines"].([]any)
	if len(lines) != 3 || lines[2] != "line 300" || lines[0] != "line 298" {
		t.Errorf("%v", lines)
	}
	if b, _ := json.Marshal(out); strings.Contains(string(b), "203.0.113.9") {
		t.Error("the access log (listener addresses) is shown")
	}
	for _, bad := range []map[string]any{{"id": id, "lines": 0}, {"id": id, "lines": 9999}, {"id": "../x"}} {
		if _, err := call(t, r, "streams.logs", bad); err == nil {
			t.Errorf("%v accepted", bad)
		}
	}
	// No log yet: an empty list, not an error.
	res2, _ := call(t, r, "streams.create", map[string]any{"kind": "icecast", "user": "example", "name": "M"})
	if out, err := call(t, r, "streams.logs", map[string]any{"id": res2["id"]}); err != nil || len(out["lines"].([]any)) != 0 {
		t.Errorf("empty: %v %v", out, err)
	}
}

func TestAStreamThatStartsAndExitsIsReportedWithItsLog(t *testing.T) {
	h, r := setup(t)
	// Not simulated: the start is checked. The service answers "active" for a moment and then is not running; its
	// log says why.
	h.Respond = func(id string, args []string) (string, error, bool) {
		switch {
		case id == "systemctl" && len(args) > 0 && args[0] == "is-active":
			return "failed", errors.New("exit status 3"), true
		case id == "journalctl":
			return "FATAL: Could not bind to port 8100\n", nil, true
		}
		return "", nil, false
	}
	_, err := call(t, r, "streams.create", map[string]any{"kind": "icecast", "user": "example", "name": "Dies"})
	if code(err) != "failed" {
		t.Fatalf("err = %v", err)
	}
	var ae *actions.Error
	if !errors.As(err, &ae) || !strings.Contains(ae.Details, "Could not bind to port 8100") || !strings.Contains(ae.Message, "stopped again") {
		t.Errorf("the reason is not shown: %+v", ae)
	}
	// Nothing is left behind: no stream, no unit file.
	status, _ := call(t, r, "streams.status", nil)
	if len(status["streams"].([]any)) != 0 {
		t.Errorf("the failed stream is still listed: %v", status["streams"])
	}
}

func TestAnOutOfDateServiceFileIsRewrittenOnStart(t *testing.T) {
	h, r := setup(t)
	h.Env.Cfg.SimulateCommands = true
	res, _ := call(t, r, "streams.create", map[string]any{"kind": "icecast", "user": "example", "name": "Old"})
	id := res["id"].(string)
	unitPath := filepath.Join(h.Base, "etc/systemd/system/nimvor-stream-"+id+".service")
	// What an earlier version wrote: no -c.
	old := strings.Replace(h.Read("/etc/systemd/system/nimvor-stream-"+id+".service"), "icecast2 -c ", "icecast2 ", 1)
	if err := os.WriteFile(unitPath, []byte(old), 0o644); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, r, "streams.control", map[string]any{"id": id, "action": "restart"}); err != nil {
		t.Fatal(err)
	}
	if got := h.Read("/etc/systemd/system/nimvor-stream-" + id + ".service"); !strings.Contains(got, "ExecStart=/usr/bin/icecast2 -c /etc/nimvor-streams/"+id+".xml") {
		t.Errorf("not rewritten:\n%s", got)
	}
}

func TestExtraMountpointsAreConfiguredAndCounted(t *testing.T) {
	for name, c := range map[string]struct {
		kind, main string
		extra      []string
		ok         bool
	}{
		"none":            {Icecast, "/live", nil, true},
		"two":             {Icecast, "/live", []string{"/rock", "/jazz"}, true},
		"the main one":    {Icecast, "/live", []string{"/live"}, false},
		"twice":           {Icecast, "/live", []string{"/a", "/a"}, false},
		"bad path":        {Icecast, "/live", []string{"rock"}, false},
		"too many":        {Icecast, "/live", []string{"/a", "/b", "/c", "/d", "/e"}, false},
		"shoutcast":       {Shoutcast, "/stream", []string{"/a"}, false},
		"path traversal":  {Icecast, "/live", []string{"/../etc"}, false},
		"space and quote": {Icecast, "/live", []string{"/a b", "/a\"b"}, false},
	} {
		if err := validateExtraMounts(c.kind, c.main, c.extra); (err == nil) != c.ok {
			t.Errorf("%s: %v", name, err)
		}
	}
	h, r := setup(t)
	h.Env.Cfg.SimulateCommands = true
	res, _ := call(t, r, "streams.create", map[string]any{"kind": "icecast", "user": "example", "name": "M"})
	id := res["id"].(string)
	up, err := call(t, r, "streams.update", map[string]any{"id": id, "extra_mounts": []string{"/rock", "/jazz"}})
	if err != nil {
		t.Fatal(err)
	}
	conf := h.Read("/etc/nimvor-streams/" + id + ".xml")
	for _, want := range []string{"<mount-name>/live</mount-name>", "<mount-name>/rock</mount-name>", "<mount-name>/jazz</mount-name>"} {
		if !strings.Contains(conf, want) {
			t.Errorf("config lacks %q", want)
		}
	}
	if got := up["extra_mounts"].([]any); len(got) != 2 {
		t.Errorf("extra_mounts = %v", got)
	}
	if _, err := call(t, r, "streams.update", map[string]any{"id": id, "extra_mounts": []string{"/live"}}); err == nil {
		t.Error("the main mount was accepted as an extra one")
	}
	// Removing them again.
	if _, err := call(t, r, "streams.update", map[string]any{"id": id, "extra_mounts": []string{}}); err != nil || strings.Contains(h.Read("/etc/nimvor-streams/"+id+".xml"), "/rock") {
		t.Errorf("not removed: %v", err)
	}

	// Statistics: the stream's listeners and traffic are those of all its mountpoints; on air means the main one.
	doc := `<icestats><listeners>5</listeners>
<source mount="/live"><listeners>2</listeners><listener_peak>3</listener_peak><bitrate>128</bitrate><total_bytes_sent>1000</total_bytes_sent><stream_start_iso8601>2026-12-01T10:00:00+0000</stream_start_iso8601></source>
<source mount="/rock"><listeners>3</listeners><listener_peak>4</listener_peak><total_bytes_sent>500</total_bytes_sent></source>
<source mount="/not-ours"><listeners>9</listeners><total_bytes_sent>9999</total_bytes_sent></source></icestats>`
	port := serve(t, http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) { _, _ = w.Write([]byte(doc)) }))
	st := collect(context.Background(), Stream{ID: "ic-00000009", Kind: Icecast, Port: port, Mount: "/live", ExtraMounts: []string{"/rock"}})
	if !st.Online || st.Listeners != 5 || st.Peak != 7 || st.BytesSent != 1500 || st.Bitrate != 128 {
		t.Errorf("%+v", st)
	}
	// Only the extra mount has a broadcaster: the station is not on air.
	st = collect(context.Background(), Stream{ID: "ic-00000009", Kind: Icecast, Port: port, Mount: "/main-down", ExtraMounts: []string{"/rock"}})
	if st.Online || st.Listeners != 3 {
		t.Errorf("only extra: %+v", st)
	}
}

func TestAStreamHasItsOwnHostnameAndPort(t *testing.T) {
	h, r := setup(t)
	h.Env.Cfg.SimulateCommands = true
	res, err := call(t, r, "streams.create", map[string]any{"kind": "icecast", "user": "example", "name": "A", "hostname": "Radio.Customer.example", "port": 8300})
	if err != nil {
		t.Fatal(err)
	}
	id := res["id"].(string)
	if res["hostname"] != "radio.customer.example" || res["port"].(float64) != 8300 || res["ports"] != "8300" {
		t.Fatalf("%v", res)
	}
	conf := h.Read("/etc/nimvor-streams/" + id + ".xml")
	if !strings.Contains(conf, "<hostname>radio.customer.example</hostname>") || !strings.Contains(conf, "<port>8300</port>") {
		t.Errorf("config:\n%s", conf)
	}
	// Broadcasters must be able to connect from outside: the listen socket names no address to bind, so Icecast
	// listens on every interface of the server.
	if strings.Contains(conf, "bind-address") || strings.Contains(conf, "shoutcast-mount") {
		t.Errorf("the listen socket is restricted:\n%s", conf)
	}
	// Without a name of its own the server's host name is used.
	res2, _ := call(t, r, "streams.create", map[string]any{"kind": "icecast", "user": "example", "name": "B"})
	if res2["hostname"] != "" || res2["port"].(float64) != PortFirst {
		t.Errorf("defaults: %v", res2)
	}
	if conf2 := h.Read("/etc/nimvor-streams/" + res2["id"].(string) + ".xml"); !strings.Contains(conf2, "<hostname>radio.example.net</hostname>") {
		t.Errorf("fallback host name:\n%s", conf2)
	}
	// Checks.
	for name, p := range map[string]map[string]any{
		"bad host":      {"hostname": "not a host"},
		"a url":         {"hostname": "http://radio.example"},
		"underscore":    {"hostname": "bad_host.example"},
		"port too low":  {"port": 80},
		"port too high": {"port": 9000},
		"port in use":   {"port": 8300},
	} {
		in := map[string]any{"kind": "icecast", "user": "example", "name": "X"}
		for k, v := range p {
			in[k] = v
		}
		if _, err := call(t, r, "streams.create", in); err == nil {
			t.Errorf("%s accepted", name)
		}
	}
	// Change the port and the host name; the old port is reported so the firewall can be closed.
	up, err := call(t, r, "streams.update", map[string]any{"id": id, "port": 8400, "hostname": "live.customer.example"})
	if err != nil || up["port"].(float64) != 8400 || up["old_ports"] != "8300" || up["hostname"] != "live.customer.example" {
		t.Fatalf("update: %v %v", up, err)
	}
	if _, err := call(t, r, "streams.update", map[string]any{"id": id, "port": PortFirst}); err == nil {
		t.Error("another stream's port was accepted")
	}
	cleared, err := call(t, r, "streams.update", map[string]any{"id": id, "hostname": ""})
	if err != nil || cleared["hostname"] != "" || !strings.Contains(h.Read("/etc/nimvor-streams/"+id+".xml"), "<hostname>radio.example.net</hostname>") {
		t.Errorf("clearing the host name: %v %v", cleared, err)
	}
	// SHOUTcast uses the next port too: it cannot sit next to the end of the range or on another stream's port.
	os.MkdirAll(filepath.Join(h.Base, "opt/nimvor-shoutcast"), 0o755)
	os.WriteFile(filepath.Join(h.Base, "opt/nimvor-shoutcast/sc_serv"), nil, 0o755)
	call(t, r, "streams.remove", map[string]any{"id": res2["id"]})
	if _, err := call(t, r, "streams.create", map[string]any{"kind": "shoutcast", "user": "example", "name": "S", "port": PortLast}); err == nil {
		t.Error("a SHOUTcast port without its second port was accepted")
	}
	if _, err := call(t, r, "streams.create", map[string]any{"kind": "shoutcast", "user": "example", "name": "S", "port": 8399}); err == nil {
		t.Error("a SHOUTcast pair overlapping another stream's port was accepted")
	}
}
