// Package streammgr runs internet radio streaming servers for website accounts: Icecast (from the distribution's
// package) and SHOUTcast DNAS (a download from shoutcast.com that the administrator confirms).
//
// A stream is one nimvor-stream-<id>.service running as the website account, so it can read and write nothing the
// account cannot, with the sandbox settings of NimVor's other per-account services. Its configuration file is
// written by NimVor (root-owned, readable by the account only, because it holds the stream's passwords), its logs
// live in a folder of its own, and it listens on a port of its own from a fixed range. The passwords are kept in the
// agent's state folder and handed out only by streams.secrets. Nothing here runs a shell.
package streammgr

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"net"
	"path/filepath"
	"regexp"
	"sort"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/changeset"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/validate"
)

// Kinds of streaming server.
const (
	Icecast   = "icecast"
	Shoutcast = "shoutcast"
)

// MaxPerAccount is the most streams one account may have: a ceiling for the agent; a hosting plan sets the number
// a customer actually gets (the panel checks it). A variable so that a test can lower it.
var MaxPerAccount = 20

// MaxExtraMounts is how many mountpoints a stream may have besides its main one.
const MaxExtraMounts = 4

const (
	// PortFirst..PortLast is the range streams get their port from. A SHOUTcast server also uses the next port,
	// so every stream reserves two.
	PortFirst = 8100
	PortLast  = 8998
	// MaxTotal limits how many streams there are.
	MaxTotal = 100

	confDir    = "/etc/nimvor-streams"
	dataDir    = "/var/lib/nimvor-streams"
	shoutDir   = "/opt/nimvor-shoutcast"
	shoutBin   = shoutDir + "/sc_serv"
	unitPrefix = "nimvor-stream-"
)

var idRe = regexp.MustCompile(`^(ic|sc)-[0-9a-f]{8}$`)

// Stream is one streaming server of an account.
type Stream struct {
	ID        string `json:"id"`
	Kind      string `json:"kind"`
	User      string `json:"user"`
	Name      string `json:"name"`
	Port      int    `json:"port"`
	Listeners int    `json:"max_listeners"`
	// Mount is the stream's path on the server (Icecast: chosen; SHOUTcast: fixed), Format and Bitrate describe what
	// the broadcaster sends (Icecast and SHOUTcast take whatever arrives; they are shown to listeners and used by
	// the player, not enforced). Token is the public id of the stream's player and its proxied address.
	Mount string `json:"mount"`
	// Hostname is the stream's own domain or subdomain ("" = the server's host name). It is what listeners and
	// broadcasters are told to connect to and what Icecast reports; its DNS record is the administrator's to make.
	Hostname string `json:"hostname,omitempty"`
	// ExtraMounts are further Icecast mountpoints of the same server (up to MaxExtraMounts); each is a separate
	// stream that a broadcaster can feed, with the stream's listener limit. They have no HTTPS address.
	ExtraMounts []string `json:"extra_mounts,omitempty"`
	Format      string   `json:"format"`
	Bitrate     int      `json:"bitrate_kbps"`
	Token       string   `json:"token"`
	// Passwords: the one the broadcasting software uses, and the administration one.
	SourcePassword string `json:"source_password"`
	AdminPassword  string `json:"admin_password"`
}

// Unit is the stream's systemd unit.
func (s Stream) Unit() string { return unitPrefix + s.ID + ".service" }

// Ports is the port or range the stream needs open ("8100" or "8100:8101").
func (s Stream) Ports() string {
	if s.Kind == Shoutcast {
		return fmt.Sprintf("%d:%d", s.Port, s.Port+1)
	}
	return fmt.Sprint(s.Port)
}

func (s Stream) confPath() string {
	if s.Kind == Shoutcast {
		return filepath.Join(confDir, s.ID+".conf")
	}
	return filepath.Join(confDir, s.ID+".xml")
}

func (s Stream) runDir() string { return filepath.Join(dataDir, s.ID) }

type state struct {
	Streams []Stream `json:"streams"`
}

func statePath(env *host.Env) string { return filepath.Join(env.Cfg.StateDir, "streams.json") }

func load(env *host.Env) state {
	var st state
	if b, err := env.Root.ReadFile(statePath(env)); err == nil {
		_ = json.Unmarshal(b, &st)
	}
	return st
}

func (st state) find(id string) (int, bool) {
	for i, s := range st.Streams {
		if s.ID == id {
			return i, true
		}
	}
	return 0, false
}

func randomHex(n int) string {
	b := make([]byte, n)
	_, _ = rand.Read(b)
	return hex.EncodeToString(b)
}

// icecastBin is the Icecast program ("" when it is not installed): Debian calls it icecast2, the RHEL family icecast.
func icecastBin(env *host.Env) string {
	for _, p := range []string{"/usr/bin/icecast2", "/usr/bin/icecast"} {
		if env.Root.Exists(p) {
			return p
		}
	}
	return ""
}

// icecastShare is the folder with Icecast's web and admin pages.
func icecastShare(env *host.Env) string {
	for _, p := range []string{"/usr/share/icecast2", "/usr/share/icecast"} {
		if env.Root.IsDir(p) {
			return p
		}
	}
	return "/usr/share/icecast2"
}

// ShoutcastInstalled reports whether the SHOUTcast DNAS program is in place.
func ShoutcastInstalled(env *host.Env) bool { return env.Root.Exists(shoutBin) }

func (s Stream) program(env *host.Env) string {
	if s.Kind == Shoutcast {
		if ShoutcastInstalled(env) {
			return shoutBin
		}
		return ""
	}
	return icecastBin(env)
}

func xmlEscape(v string) string {
	r := strings.NewReplacer("&", "&amp;", "<", "&lt;", ">", "&gt;", `"`, "&quot;", "'", "&apos;")
	return r.Replace(v)
}

// config renders the server's configuration file.
func (s Stream) config(env *host.Env, hostname string) string {
	if s.Hostname != "" {
		hostname = s.Hostname
	}
	dir := s.runDir()
	if s.Kind == Shoutcast {
		var b strings.Builder
		b.WriteString("; Managed by NimVor. Do not edit: changes are overwritten.\n")
		fmt.Fprintf(&b, "portbase=%d\npassword=%s\nadminpassword=%s\nmaxuser=%d\n", s.Port, s.SourcePassword, s.AdminPassword, s.Listeners)
		fmt.Fprintf(&b, "logfile=%s/sc_serv.log\nw3clog=%s/sc_w3c.log\nbanfile=%s/sc_serv.ban\nripfile=%s/sc_serv.rip\n", dir, dir, dir, dir)
		b.WriteString("publicserver=never\nstreamid_1=1\nstreampath_1=/stream\n")
		return b.String()
	}
	share := icecastShare(env)
	var b strings.Builder
	b.WriteString("<!-- Managed by NimVor. Do not edit: changes are overwritten. -->\n<icecast>\n")
	fmt.Fprintf(&b, "  <limits>\n    <clients>%d</clients>\n    <sources>2</sources>\n    <queue-size>524288</queue-size>\n    <client-timeout>30</client-timeout>\n    <header-timeout>15</header-timeout>\n    <source-timeout>10</source-timeout>\n    <burst-size>65535</burst-size>\n  </limits>\n", s.Listeners)
	fmt.Fprintf(&b, "  <authentication>\n    <source-password>%s</source-password>\n    <relay-password>%s</relay-password>\n    <admin-user>admin</admin-user>\n    <admin-password>%s</admin-password>\n  </authentication>\n", s.SourcePassword, s.AdminPassword, s.AdminPassword)
	fmt.Fprintf(&b, "  <hostname>%s</hostname>\n  <listen-socket>\n    <port>%d</port>\n  </listen-socket>\n  <fileserve>1</fileserve>\n", xmlEscape(hostname), s.Port)
	fmt.Fprintf(&b, "  <paths>\n    <basedir>%s</basedir>\n    <logdir>%s/logs</logdir>\n    <webroot>%s/web</webroot>\n    <adminroot>%s/admin</adminroot>\n    <pidfile>%s/icecast.pid</pidfile>\n    <alias source=\"/\" destination=\"/status.xsl\"/>\n  </paths>\n", share, dir, share, share, dir)
	for _, m := range append([]string{s.Mount}, s.ExtraMounts...) {
		fmt.Fprintf(&b, "  <mount type=\"normal\">\n    <mount-name>%s</mount-name>\n    <max-listeners>%d</max-listeners>\n    <stream-name>%s</stream-name>\n    <public>0</public>\n  </mount>\n", xmlEscape(m), s.Listeners, xmlEscape(s.Name))
	}
	b.WriteString("  <logging>\n    <accesslog>access.log</accesslog>\n    <errorlog>error.log</errorlog>\n    <loglevel>3</loglevel>\n  </logging>\n  <security>\n    <chroot>0</chroot>\n  </security>\n</icecast>\n")
	return b.String()
}

// command is the program's command line: Icecast takes its configuration file with -c (without it, it prints its
// usage and exits); SHOUTcast takes the file as its only argument.
func (s Stream) command(prog string) string {
	if s.Kind == Shoutcast {
		return prog + " " + s.confPath()
	}
	return prog + " -c " + s.confPath()
}

// unit renders the systemd unit; slice is the account's resource-limit slice ("" when it has none).
func (s Stream) unit(prog, slice string) string {
	var b strings.Builder
	label := "Icecast"
	if s.Kind == Shoutcast {
		label = "SHOUTcast"
	}
	fmt.Fprintf(&b, "# Managed by NimVor. Do not edit.\n[Unit]\nDescription=NimVor %s stream %s (%s)\nAfter=network.target\nStartLimitIntervalSec=60\nStartLimitBurst=10\n\n", label, s.ID, s.User)
	fmt.Fprintf(&b, "[Service]\nType=simple\nUser=%s\nGroup=%s\nExecStart=%s\nRestart=on-failure\nRestartSec=5s\n", s.User, s.User, s.command(prog))
	b.WriteString("NoNewPrivileges=yes\nPrivateTmp=yes\nProtectSystem=full\nProtectHome=yes\nProtectKernelTunables=yes\nProtectKernelModules=yes\nProtectControlGroups=yes\nLockPersonality=yes\nUMask=0027\n")
	fmt.Fprintf(&b, "ReadWritePaths=%s\n", s.runDir())
	if slice != "" {
		fmt.Fprintf(&b, "Slice=%s\n", slice)
	}
	b.WriteString("\n[Install]\nWantedBy=multi-user.target\n")
	return b.String()
}

// nextPort returns the first free port pair in the range: not used by another stream and, outside tests, not
// listening on this machine.
func nextPort(env *host.Env, st state) (int, error) {
	used := map[int]bool{}
	for _, s := range st.Streams {
		used[s.Port], used[s.Port+1] = true, true
	}
	for p := PortFirst; p+1 <= PortLast; p += 2 {
		if used[p] || used[p+1] {
			continue
		}
		if !env.Cfg.SimulateCommands && !(portFree(p) && portFree(p+1)) {
			continue
		}
		return p, nil
	}
	return 0, actions.Conflict("There is no free streaming port left.")
}

// portsOf returns the ports a stream really uses (SHOUTcast uses the next one too).
func (s Stream) portsOf() []int {
	if s.Kind == Shoutcast {
		return []int{s.Port, s.Port + 1}
	}
	return []int{s.Port}
}

// validatePort checks a port an administrator chose for stream self (empty ID for a new one): in the range, not used by
// another stream and, outside tests, free on this machine. It may be the stream's own current port.
func validatePort(env *host.Env, st state, self Stream, port int) error {
	need := []int{port}
	if self.Kind == Shoutcast {
		need = append(need, port+1)
	}
	for _, p := range need {
		if p < PortFirst || p > PortLast {
			return &validate.Error{Field: "port", Message: fmt.Sprintf("%d to %d", PortFirst, PortLast)}
		}
	}
	for _, other := range st.Streams {
		if other.ID == self.ID {
			continue
		}
		for _, used := range other.portsOf() {
			for _, p := range need {
				if used == p {
					return &validate.Error{Field: "port", Message: fmt.Sprintf("port %d is used by another stream", p)}
				}
			}
		}
	}
	if !env.Cfg.SimulateCommands && port != self.Port {
		for _, p := range need {
			if !portFree(p) {
				return &validate.Error{Field: "port", Message: fmt.Sprintf("port %d is in use on this server", p)}
			}
		}
	}
	return nil
}

func portFree(p int) bool {
	l, err := net.Listen("tcp", fmt.Sprintf(":%d", p))
	if err != nil {
		return false
	}
	_ = l.Close()
	return true
}

// hostName is the name listeners are told about: the server's host name.
func hostName(env *host.Env) string {
	if b, err := env.Root.ReadFile("/etc/hostname"); err == nil {
		if h := strings.TrimSpace(string(b)); h != "" {
			return h
		}
	}
	return "localhost"
}

func public(env *host.Env, s Stream) map[string]any {
	return map[string]any{
		"id": s.ID, "kind": s.Kind, "user": s.User, "name": s.Name, "port": s.Port, "ports": s.Ports(),
		"max_listeners": s.Listeners, "mount": s.Mount, "hostname": s.Hostname, "extra_mounts": append([]string{}, s.ExtraMounts...), "format": s.Format, "bitrate_kbps": s.Bitrate, "token": s.Token, "unit": s.Unit(), "active": env.UnitActive(context.Background(), s.Unit()),
		"program_present": s.program(env) != "",
	}
}

func validateName(name string) error {
	if len(name) == 0 || len(name) > 60 || strings.ContainsAny(name, "\n\r\x00<>&\"'") {
		return &validate.Error{Field: "name", Message: "1–60 characters on one line, without < > & or quotes"}
	}
	return nil
}

var mountRe = regexp.MustCompile(`^/[a-z0-9][a-z0-9._-]{0,39}$`)

// Formats the player and the stream list know.
var formats = map[string]string{"mp3": "audio/mpeg", "aac": "audio/aac", "ogg": "audio/ogg", "opus": "audio/ogg"}

// ContentType is the media type a browser plays the stream as.
func (s Stream) ContentType() string { return formats[s.Format] }

func validateMedia(kind, mount, format string, bitrate int) error {
	if kind == Icecast && !mountRe.MatchString(mount) {
		return &validate.Error{Field: "mount", Message: "a path such as /live: lowercase letters, digits, '.', '_' or '-', up to 40 characters"}
	}
	if _, ok := formats[format]; !ok || (kind == Shoutcast && format != "mp3" && format != "aac") {
		return &validate.Error{Field: "format", Message: "mp3, aac, ogg or opus (SHOUTcast: mp3 or aac)"}
	}
	if bitrate < 0 || bitrate > 512 {
		return &validate.Error{Field: "bitrate_kbps", Message: "0 (unknown) to 512"}
	}
	return nil
}

// validateExtraMounts checks the extra mountpoints of an Icecast stream: valid paths, no duplicates, none the main one.
func validateExtraMounts(kind, main string, extra []string) error {
	if len(extra) == 0 {
		return nil
	}
	if kind != Icecast {
		return &validate.Error{Field: "extra_mounts", Message: "only Icecast has more than one mountpoint"}
	}
	if len(extra) > MaxExtraMounts {
		return &validate.Error{Field: "extra_mounts", Message: fmt.Sprintf("at most %d", MaxExtraMounts)}
	}
	seen := map[string]bool{main: true}
	for _, m := range extra {
		if !mountRe.MatchString(m) {
			return &validate.Error{Field: "extra_mounts", Message: m + " is not a valid mountpoint"}
		}
		if seen[m] {
			return &validate.Error{Field: "extra_mounts", Message: m + " is used twice"}
		}
		seen[m] = true
	}
	return nil
}

func validateListeners(n int) error {
	if n < 1 || n > 10000 {
		return &validate.Error{Field: "max_listeners", Message: "1 to 10000"}
	}
	return nil
}

// stageState stages the state file in set.
func stageState(env *host.Env, set *changeset.Set, st state) {
	sort.Slice(st.Streams, func(i, j int) bool { return st.Streams[i].ID < st.Streams[j].ID })
	b, _ := json.MarshalIndent(st, "", "  ")
	set.Write(statePath(env), b, 0o600, agentfs.RootOwner)
}
