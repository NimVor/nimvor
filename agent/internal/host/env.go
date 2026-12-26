// Package host bundles what modifying actions need: the confined writer,
// the command runner, the job manager and helpers implementing the
// validate-then-reload discipline.
package host

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"log/slog"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/changeset"
	"github.com/NimVor/nimvor/agent/internal/config"
	"github.com/NimVor/nimvor/agent/internal/discovery"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/filesystem"
	"github.com/NimVor/nimvor/agent/internal/jobs"
	"github.com/NimVor/nimvor/agent/internal/logging"
	"github.com/NimVor/nimvor/agent/internal/platform"
	"github.com/NimVor/nimvor/agent/internal/users"
	"github.com/NimVor/nimvor/agent/internal/validate"
)

// Env is shared by all modifying actions.
type Env struct {
	Cfg       config.Config
	Root      filesystem.Root
	Writer    agentfs.Writer
	Platform  platform.Platform
	M         platform.Managed
	Runner    execx.Runner
	Jobs      *jobs.Manager
	Log       *slog.Logger
	Discovery discovery.Service
	Now       func() time.Time
	// Web is the active web engine; nil means Nginx (see WebEngine).
	Web WebEngine
}

// New builds an Env with the write policy derived from the platform
// layout and configuration.
func New(cfg config.Config, root filesystem.Root, p platform.Platform, r execx.Runner, j *jobs.Manager, log *slog.Logger) *Env {
	m := p.Managed()
	if cfg.WebUser != "" {
		m.WebUser = cfg.WebUser
	}
	patterns := []string{
		filepath.Join(m.NginxAvailable, "nimvor-*.conf"),
		filepath.Join(m.NginxEnabled, "nimvor-*.conf"),
		filepath.Join(m.ApacheAvailable, "nimvor-*.conf"),
		filepath.Join(m.ApacheEnabled, "nimvor-*.conf"),
		filepath.Join(m.PoolDir("*"), "nimvor-*.conf"),
		filepath.Join(m.CronDir, "nimvor-*"),
		filepath.Join(m.UnitDir, "nimvor-worker-*.service"),
		// Streaming servers (streammgr): units, configuration files with the stream passwords, the accounts' log
		// folders and the SHOUTcast program.
		filepath.Join(m.UnitDir, "nimvor-stream-*.service"),
		"/etc/nimvor-streams",
		"/etc/nginx/nimvor-streams.d",
		"/etc/nginx/nimvor-streams.d/*",
		"/etc/nimvor-streams/**",
		// Containers (containers): data folders, and the short-lived files that hold a new container's environment.
		"/var/lib/nimvor-containers",
		"/var/lib/nimvor-containers/**",
		"/var/lib/nimvor-streams",
		"/var/lib/nimvor-streams/**",
		"/opt/nimvor-shoutcast",
		"/opt/nimvor-shoutcast/**",
		filepath.Join(m.UnitDir, "nimvor-fpm-*.service"),
		// The sandbox drop-in of the PHP-FPM services (EnsureFPMSandbox).
		filepath.Join(m.UnitDir, fmt.Sprintf(m.PHPFPMUnit, "*")+".d"),
		filepath.Join(m.UnitDir, fmt.Sprintf(m.PHPFPMUnit, "*")+".d", FPMSandboxFile),
		"/etc/nimvor-fpm/**",
		"/etc/nimvor-cron/**",
		// MongoDB admin connection string (mongomgr): root-only, holds the
		// credentials NimVor uses to reach MongoDB once authentication is on.
		"/etc/nimvor",
		"/etc/nimvor/mongo-admin.uri",
		"/etc/nimvor/tenants.nft",
		// PostgreSQL provisioning role (pgmgr): root-only.
		"/etc/nimvor/pg-admin.json",
		// PostgreSQL's pg_hba.conf (pgmgr): on the RHEL family it answers 127.0.0.1 with "ident", so NimVor adds one
		// marked block that allows password logins there, and keeps the original beside it.
		"/var/lib/pgsql/data/pg_hba.conf*",
		"/var/lib/pgsql/*/data/pg_hba.conf*",
		"/etc/postgresql/*/*/pg_hba.conf*",
		// Nginx's page cache of PHP websites (sites): owned by the web server's account.
		"/var/cache/nimvor-fastcgi",
		"/var/cache/nimvor-fastcgi/**",
		"/var/cache/nimvor-apache-cache",
		"/var/cache/nimvor-apache-cache/**",
		m.SSHDropIn,
		// Ubuntu 22.10+: sshd is started by ssh.socket, which decides the port.
		filepath.Join(m.UnitDir, "ssh.socket.d"),
		// The tuning page comments out the http directives it now manages in the distribution's nginx.conf.
		filepath.Join(filepath.Dir(m.NginxAvailable), "nginx.conf"),
		filepath.Join(m.UnitDir, "ssh.socket.d", "nimvor-port.conf"),
		m.SFTPDropIn,
		m.SFTPKeysDir + "/**",
		// Jailed shells: the sandboxing login shell and, where AppArmor
		// restricts user namespaces, the group-only bubblewrap copy.
		"/usr/local/sbin/nimvor-jailsh",
		"/usr/local/lib/nimvor/bwrap",
		// WordPress toolkit: the pinned, checksum-verified WP-CLI.
		"/usr/local/lib/nimvor",
		"/usr/local/lib/nimvor/wp-cli.phar",
		// PHP Manager: the ionCube Loader, one verified file per PHP version,
		// and (Debian) the module file phpenmod links. On RHEL the loader's
		// php.d file is covered by the pattern below.
		"/usr/local/lib/nimvor/ioncube",
		"/usr/local/lib/nimvor/ioncube/**",
		"/etc/php/*/mods-available/ioncube.ini",
		// Disk quotas: only the quota options of the websites' file system entry.
		"/etc/fstab",
		// ... and the half-written quota file a failed quotacheck leaves at the mount point.
		"/aquota.user.new",
		"/*/aquota.user.new",
		"/*/*/aquota.user.new",
		m.FTPDir + "/**",
		m.DNSZoneDir + "/**",
		m.DNSConfFile,
		"/etc/apparmor.d/local/usr.sbin.named",
		m.NSDConf,
		m.KnotConf,
		m.KnotConf + ".pre-nimvor",
		m.NSDConf + ".pre-nimvor",
		m.PDNSConf,
		m.PDNSStateDir,
		// The one file NimVor adds to the system certificate trust store (localca): its local CA's public certificate.
		m.Trust.AnchorFile,
		m.PDNSStateDir + "/nimvor-dnssec.db*",
		m.MailDir + "/**",
		m.VmailDir + "/**",
		m.PostfixDir + "/main.cf",
		m.PostfixDir + "/master.cf",
		m.DovecotAuthConf,
		m.DovecotDropIn,
		filepath.Join(filepath.Dir(m.DovecotDropIn), "99-nimvor-sieve.conf"),
		filepath.Join(filepath.Dir(m.DovecotDropIn), "99-nimvor-tuning.conf"),
		filepath.Join(filepath.Dir(m.DovecotDropIn), "99-nimvor-names.conf"),
		"/etc/rspamd/local.d/*",
		// MongoDB's main configuration file (port, bindIp, authorization).
		"/etc/mongod.conf",
		// MariaDB/MySQL server settings NimVor manages (its own drop-in only).
		"/etc/mysql/mariadb.conf.d/zz-nimvor.cnf",
		"/etc/mysql/mysql.conf.d/zz-nimvor.cnf",
		"/etc/my.cnf.d/zz-nimvor.cnf",
		m.WebmailDir + "/**",
		"/etc/tmpfiles.d/nimvor-*.conf",
		// The PHP-FPM pools' socket folder, created when missing
		// (EnsurePHPSocketDir; only the folder, not what is in it).
		m.PHPSocketDir,
		m.NginxAvailable,
		m.ApacheAvailable,
		filepath.Join(filepath.Dir(m.NginxAvailable), "nimvor-tls.conf"),
		filepath.Join(filepath.Dir(m.NginxAvailable), "nimvor-http3.conf"),
		// NimVor's managed Nginx tuning drop-in (http context), nothing else in conf.d.
		filepath.Join(filepath.Dir(m.NginxAvailable), "conf.d", "zz-nimvor-tuning.conf"),
		m.WebmailData + "/**",
		filepath.Join(m.UnitDir, "nimvor-opendkim.service"),
		filepath.Join(m.UnitDir, "nimvor-ftpd.service"),
		filepath.Join(m.UnitDir, "nimvor-greylist.service"),
		filepath.Join(m.UnitDir, "nimvor-greylist.socket"),
		filepath.Join(m.UnitDir, "nimvor-mailrate.service"),
		filepath.Join(m.UnitDir, "nimvor-mailrate.socket"),
		m.Fail2banJail,
		m.ACMERoot + "/**",
		cfg.SitesRoot + "/**",
		cfg.StateDir + "/**",
		cfg.BackupDir + "/**",
		WorkersDir + "/**",
		RuntimesDir + "/**",
		// Database tools (dbtools): phpMyAdmin and Adminer, their snippet in the panel's Nginx site, and the
		// include line in that site (nothing else in it).
		DBToolsDir + "/**",
		DBToolsNginxDir + "/**",
		filepath.Join(m.NginxAvailable, "nimvor-panel.conf"),
		// Website accounts' personal crontab and at jobs are refused.
		"/etc/cron.deny", "/etc/at.deny",
		// The host-name → address mapping, kept in step with the server's
		// host name so the machine resolves its own name to its real
		// address (not Debian's 127.0.1.1 placeholder).
		"/etc/hosts",
		// Local development names that need a wildcard (localdns): NimVor's own drop-in for a dnsmasq already running.
		"/etc/dnsmasq.d/nimvor-local.conf",
		// RHEL: switching a PHP extension edits its php.d file; NimVor's
		// php.ini settings are php.d/99-nimvor.ini there.
		"/etc/opt/remi/php*/php.d/*.ini",
		"/etc/php/*/fpm/conf.d/99-nimvor.ini",
		"/etc/php/*/cli/conf.d/99-nimvor.ini",
		// Website statistics: NimVor's own AWStats configurations.
		"/etc/awstats/awstats.nimvor-*.conf",
		// More PHP versions on Ubuntu: NimVor's source of the ondrej/php PPA
		// and its pinned key (phpmgr), nothing else under /etc/apt.
		"/etc/apt/keyrings",
		"/etc/apt/keyrings/nimvor-ondrej-php.asc",
		"/etc/apt/sources.list.d/nimvor-ondrej-php.sources",
		// MongoDB's repository (mongomgr): NimVor's key, APT source and DNF
		// repo file, nothing else under /etc/apt or /etc/yum.repos.d.
		"/etc/apt/keyrings/nimvor-mongodb-*.asc",
		"/etc/apt/sources.list.d/nimvor-mongodb-*.sources",
		"/etc/yum.repos.d/nimvor-mongodb-*.repo",
		// The browser for the websites' pictures (shotmgr): Google Chrome's
		// repository, with NimVor's own key, APT source and DNF repo file.
		"/etc/apt/keyrings/nimvor-google-chrome.asc",
		"/etc/apt/sources.list.d/nimvor-google-chrome.sources",
		"/etc/yum.repos.d/nimvor-google-chrome.repo",
		// Docker's repository on the RHEL family (containers).
		"/etc/yum.repos.d/nimvor-docker-ce.repo",
		"/etc/apt/keyrings/nimvor-docker-ce.asc",
		"/etc/apt/sources.list.d/nimvor-docker-ce.sources",
	}
	return &Env{
		Cfg: cfg, Root: root, Platform: p, M: m, Runner: r, Jobs: j, Log: log,
		Writer:    agentfs.Writer{Root: root, Policy: agentfs.Policy{Patterns: patterns}},
		Discovery: discovery.Service{Root: root, Platform: p, Runner: r},
		Now:       func() time.Time { return time.Now().UTC() },
	}
}

// Changes starts a changeset whose originals are kept under the state dir.
func (e *Env) Changes(label string) *changeset.Set {
	return changeset.New(e.Writer, filepath.Join(e.Cfg.StateDir, "config-backups"), label)
}

// EnsurePHPSocketDir adds to set the folder NimVor's PHP-FPM pools (website
// and webmail pools) create their sockets in, and its tmpfiles.d entry that
// recreates it at every boot (it is on a tmpfs). On RHEL no PHP package
// creates it for Remi's parallel versions: without it a pool cannot bind
// its socket and Nginx answers 502.
func (e *Env) EnsurePHPSocketDir(set *changeset.Set) {
	if e.M.PHPSocketTmpfiles == "" {
		return
	}
	set.Write(e.M.PHPSocketTmpfiles, []byte("# Managed by NimVor: PHP-FPM sockets of websites.\nd "+e.M.PHPSocketDir+" 0755 root root -\n"), 0o644, agentfs.RootOwner)
	if !e.Root.Exists(e.M.PHPSocketDir) {
		set.Mkdir(e.M.PHPSocketDir, 0o755, agentfs.RootOwner)
	}
}

// Decode strictly decodes params and maps validation errors.
func Decode(params json.RawMessage, v any) error {
	return actions.DecodeParams(params, v)
}

// Invalid converts a validation error into an action error.
func Invalid(err error) error {
	var ve *validate.Error
	if errors.As(err, &ve) {
		return actions.InvalidParams(ve.Error())
	}
	return err
}

// Output trims and redacts command output for Error.Details.
func Output(b []byte) string {
	s := strings.TrimSpace(logging.Redact(string(b)))
	if len(s) > 4000 {
		s = s[:4000] + "…"
	}
	return s
}

// Why explains a failed command: its output, or when it printed nothing,
// the error itself (exit status, not found, timed out), which would
// otherwise leave the reason blank.
func Why(out []byte, err error) string {
	if s := Output(out); s != "" {
		return s
	}
	if err != nil {
		return err.Error()
	}
	return ""
}

// IPv6 reports whether the host has IPv6 enabled (listening on [::] fails
// otherwise).
func (e *Env) IPv6() bool {
	// procfs reports size 0 for every file, so read the content.
	b, err := os.ReadFile(filepath.Join(e.Cfg.ProcDir, "net/if_inet6"))
	return err == nil && len(bytes.TrimSpace(b)) > 0
}

// PrecheckNginx verifies the current configuration before NimVor changes it,
// so a pre-existing problem is not blamed on (or hidden by) the change.
func (e *Env) PrecheckNginx(ctx context.Context) error {
	out, err := e.Runner.Run(ctx, "nginx", "-t")
	if err != nil {
		return actions.Failed("The current Nginx configuration is already invalid, before any change by NimVor. Fix it first (run nginx -t on the server); NimVor did not change anything.", Output(out))
	}
	return nil
}

// Precheck wraps a configuration test failure that existed before NimVor changed anything: it is the administrator's to fix,
// and NimVor changed nothing.
func Precheck(server string, err error) error {
	var ve *changeset.ValidationError
	out := ""
	if errors.As(err, &ve) {
		out = ve.Output
	}
	return actions.Failed("The current "+server+" configuration is already invalid, before any change by NimVor. Fix it first; NimVor did not change anything.", out)
}

// NginxTest runs "nginx -t" and returns a ValidationError on failure.
func (e *Env) NginxTest(ctx context.Context) error {
	out, err := e.Runner.Run(ctx, "nginx", "-t")
	if err != nil {
		return &changeset.ValidationError{Step: "nginx -t", Output: Output(out), Err: err}
	}
	return nil
}

// ApacheTest runs the Apache configuration test ("apache2 -t -f file") on a configuration of NimVor's own and returns a
// ValidationError on failure.
func (e *Env) ApacheTest(ctx context.Context, bin, file string) error {
	e.ensureApacheRuntimeDir(file)
	out, err := e.Runner.Run(ctx, bin, "-t", "-f", file)
	if err != nil {
		return &changeset.ValidationError{Step: bin + " -t", Output: Output(out), Err: err}
	}
	return nil
}

// ensureApacheRuntimeDir makes the runtime folder NimVor's own Apache configuration names. Apache's configuration test fails with
// "DefaultRuntimeDir must be a valid directory" when it is missing, and systemd removes it (RuntimeDirectory=) every time the
// service stops, so a test made while the service is stopped, as before every start, needs it created again.
func (e *Env) ensureApacheRuntimeDir(file string) {
	b, err := e.Root.ReadFile(file)
	if err != nil {
		return
	}
	for _, l := range strings.Split(string(b), "\n") {
		f := strings.Fields(l)
		if len(f) == 2 && f[0] == "DefaultRuntimeDir" && strings.HasPrefix(f[1], "/run/nimvor-apache") && !strings.Contains(f[1], "..") {
			if p, err := e.Root.Path(f[1]); err == nil {
				_ = os.MkdirAll(p, 0o755)
			}
		}
	}
}

// FPMTest validates the PHP-FPM configuration of version v.
func (e *Env) FPMTest(ctx context.Context, v string) error {
	id := fmt.Sprintf(e.M.PHPFPMBinary, v)
	if !e.Runner.Available(id) {
		return &changeset.ValidationError{Step: "php-fpm" + v + " -t", Err: fmt.Errorf("PHP %s FPM is not installed", v)}
	}
	out, err := e.Runner.Run(ctx, id, "-t")
	if err != nil {
		return &changeset.ValidationError{Step: "php-fpm" + v + " -t", Output: Output(out), Err: err}
	}
	return nil
}

// NginxAtLeast reports whether the installed Nginx is at least maj.min.patch.
func (e *Env) NginxAtLeast(ctx context.Context, maj, min, patch int) bool {
	out, _ := e.Runner.Run(ctx, "nginx", "-v")
	mm := nginxVersionRe.FindStringSubmatch(string(out))
	if mm == nil {
		return false
	}
	v := [3]int{}
	for i := range v {
		v[i], _ = strconv.Atoi(mm[i+1])
	}
	want := [3]int{maj, min, patch}
	for i := range v {
		if v[i] != want[i] {
			return v[i] > want[i]
		}
	}
	return true
}

var nginxVersionRe = regexp.MustCompile(`nginx/([0-9]+)\.([0-9]+)\.([0-9]+)`)

// UnitActive reports whether a systemd unit is active.
func (e *Env) UnitActive(ctx context.Context, unit string) bool {
	out, _ := e.Runner.Run(ctx, "systemctl", "is-active", "--", unit)
	return strings.TrimSpace(string(out)) == "active"
}

// Systemctl runs a lifecycle verb on a unit.
func (e *Env) Systemctl(ctx context.Context, verb, unit string) error {
	switch verb {
	case "start", "stop", "restart", "reload", "enable", "disable", "try-reload-or-restart":
	default:
		return fmt.Errorf("unsupported systemctl verb %q", verb)
	}
	if err := validate.Unit("unit", unit); err != nil {
		return err
	}
	out, err := e.Runner.Run(ctx, "systemctl", verb, "--", unit)
	if err != nil {
		return fmt.Errorf("systemctl %s %s failed: %s", verb, unit, Output(out))
	}
	return nil
}

// JournalTail returns the last lines a unit logged (for error details;
// empty when the journal is unavailable).
func (e *Env) JournalTail(ctx context.Context, unit string, lines int) string {
	if validate.Unit("unit", unit) != nil || !e.Runner.Available("journalctl") {
		return ""
	}
	out, err := e.Runner.Run(ctx, "journalctl", "--no-pager", "-o", "cat", "-n", fmt.Sprint(lines), "-u", unit)
	if err != nil {
		return ""
	}
	return Output(out)
}

// Describe lists each path's mode, owner and SELinux label (for error
// details when a service cannot read what NimVor wrote).
func (e *Env) Describe(paths ...string) string {
	var b strings.Builder
	for _, hp := range paths {
		real, err := e.Root.Path(hp)
		if err != nil {
			continue
		}
		fi, err := os.Lstat(real)
		if err != nil {
			fmt.Fprintf(&b, "%s: %v\n", hp, err)
			continue
		}
		owner := ""
		if st, ok := fi.Sys().(*syscall.Stat_t); ok {
			owner = fmt.Sprintf("%d:%d", st.Uid, st.Gid)
		}
		label := make([]byte, 256)
		n, _ := syscall.Getxattr(real, "security.selinux", label)
		if n < 0 {
			n = 0
		}
		fmt.Fprintf(&b, "%s %s %s %s\n", fi.Mode(), owner, strings.TrimRight(string(label[:n]), "\x00"), hp)
	}
	return b.String()
}

// DaemonReload reloads systemd unit files.
func (e *Env) DaemonReload(ctx context.Context) error {
	out, err := e.Runner.Run(ctx, "systemctl", "daemon-reload")
	if err != nil {
		return fmt.Errorf("systemctl daemon-reload failed: %s", Output(out))
	}
	return nil
}

// ReloadNginx tests the configuration and reloads Nginx if it is running.
func (e *Env) ReloadNginx(ctx context.Context) error {
	if err := e.reloadNginxOnly(ctx); err != nil {
		return err
	}
	// Whoever changed an Nginx-syntax file (streams, database tools, webmail, real-IP, protection...) also needs the live
	// Apache instance brought in line while Apache is the web server; a failure here undoes their change like any other.
	if LiveRefresh != nil && e.Web != nil && e.Web.ID() == "apache" {
		return LiveRefresh(ctx, e)
	}
	return nil
}

// LiveRefresh re-renders NimVor's live Apache instance from what NimVor knows (the saved websites and the services' own state)
// and reloads it. Set by package sites.
var LiveRefresh func(ctx context.Context, e *Env) error

// RefreshCertHook writes the certificate renewal hook that reloads whichever web server runs (set by the certificate package; nil in tests of other packages).
var RefreshCertHook func(e *Env) error

func (e *Env) reloadNginxOnly(ctx context.Context) error {
	if err := e.NginxTest(ctx); err != nil {
		return err
	}
	if !e.UnitActive(ctx, e.M.NginxUnit) {
		e.Log.Warn("nginx is not running; configuration written but not loaded")
		return nil
	}
	return e.Systemctl(ctx, "reload", e.M.NginxUnit)
}

// PrepareFPM, when set (by package selinux), repairs what a PHP-FPM
// version needs before it is (re)loaded; true: it changed something that
// takes a restart, not a reload.
var PrepareFPM func(ctx context.Context, e *Env, v string) bool

// ReloadFPM reloads (or starts) PHP-FPM for version v after a config test.
func (e *Env) ReloadFPM(ctx context.Context, v string) error {
	if err := e.FPMTest(ctx, v); err != nil {
		return err
	}
	unit := e.M.FPMUnit(v)
	restart := PrepareFPM != nil && PrepareFPM(ctx, e, v)
	sandboxed, err := e.EnsureFPMSandbox(ctx, v)
	if err != nil {
		e.Log.Warn("php-fpm sandbox not applied", "version", v, "error", err)
	}
	if (restart || sandboxed) && e.UnitActive(ctx, unit) {
		// A reload keeps the old process (its SELinux domain, its
		// sandbox).
		return e.Systemctl(ctx, "restart", unit)
	}
	if e.UnitActive(ctx, unit) {
		return e.Systemctl(ctx, "reload", unit)
	}
	return e.Systemctl(ctx, "start", unit)
}

// Accounts reads /etc/passwd through the root.
func (e *Env) Accounts() ([]users.User, error) {
	return users.Discover(e.Root, e.Platform.Paths().PasswdFile)
}

// LookupUser returns the account with this name.
func (e *Env) LookupUser(name string) (users.User, error) {
	all, err := e.Accounts()
	if err != nil {
		return users.User{}, err
	}
	for _, u := range all {
		if u.Name == name {
			return u, nil
		}
	}
	return users.User{}, fmt.Errorf("user %s does not exist", name)
}

// Credential returns an execx credential for an unprivileged site user.
func (e *Env) Credential(name string) (*execx.Credential, users.User, error) {
	u, err := e.LookupUser(name)
	if err != nil {
		return nil, u, err
	}
	if u.UID < 1000 || u.UID >= 60000 {
		return nil, u, fmt.Errorf("user %s is a system account; NimVor only runs commands as regular accounts", name)
	}
	if why := e.PrivilegedAccount(name, u.GID); why != "" {
		return nil, u, fmt.Errorf("user %s has administrator rights (%s); NimVor never runs commands as such an account", name, why)
	}
	return &execx.Credential{UID: uint32(u.UID), GID: uint32(u.GID), Home: u.Home, Slice: e.AccountSlice(name)}, u, nil
}

// AccountSlice is the slice a system user's processes run in when its
// hosting account has resource limits ("" otherwise). The limits package
// keeps the assignment in the state directory.
func (e *Env) AccountSlice(user string) string {
	b, err := e.Root.ReadFile(filepath.Join(e.Cfg.StateDir, "limits.json"))
	if err != nil {
		return ""
	}
	var st struct {
		Accounts map[string]struct {
			Users []string `json:"users"`
		} `json:"accounts"`
	}
	if json.Unmarshal(b, &st) != nil {
		return ""
	}
	for acct, a := range st.Accounts {
		for _, u := range a.Users {
			if u == user {
				return "nimvor-" + acct + ".slice"
			}
		}
	}
	return ""
}

// WebUser returns the account Nginx runs as.
func (e *Env) WebUser() (users.User, error) { return e.LookupUser(e.M.WebUser) }

// FailWithValidation converts changeset validation errors to user-facing
// action errors (with the redacted tool output as details).
func FailWithValidation(what string, err error) error {
	var ve *changeset.ValidationError
	if errors.As(err, &ve) {
		return actions.Failed(fmt.Sprintf("%s: %s rejected the new configuration. The previous configuration was restored; nothing was changed.", what, ve.Step), ve.Output)
	}
	var ae *actions.Error
	if errors.As(err, &ae) {
		return ae
	}
	return actions.Failed(what+": "+logging.Redact(err.Error()), "")
}

// Run is a small helper returning combined output and a redacted error.
func (e *Env) Run(ctx context.Context, id string, args ...string) (string, error) {
	out, err := e.Runner.Run(ctx, id, args...)
	if err != nil {
		return Output(out), fmt.Errorf("%s failed: %s", id, Output(out))
	}
	return string(bytes.TrimSpace(out)), nil
}

// StripSetID removes setuid and setgid bits from everything under dir,
// running as the account that owns it (after extracting an archive as that
// account: backups restored, applications installed).
func (e *Env) StripSetID(ctx context.Context, cred *execx.Credential, dir string) error {
	out, err := e.Runner.RunWith(ctx, "sh", execx.Opts{As: cred, Dir: dir, Timeout: -1},
		"-c", `find "$1" -xdev -perm /6000 ! -type l -exec chmod ug-s {} +`, "strip-setid", dir)
	if err != nil {
		return fmt.Errorf("removing setuid/setgid bits: %v %s", err, Output(out))
	}
	return nil
}

// WorkersDir holds the launcher scripts of background workers. The worker
// runs as the website account, which cannot enter the state directory
// (0700), so the launchers are kept here: the directory is 0711 root (no
// listing) and each launcher is 0640 root:<account's group>, readable by
// its own account only (it carries the worker's environment variables).
const WorkersDir = "/var/lib/nimvor-workers"

// DBToolsDir holds the database tools (phpMyAdmin, Adminer); DBToolsNginxDir the Nginx snippet that serves them.
const (
	DBToolsDir      = "/var/lib/nimvor-dbtools"
	DBToolsNginxDir = "/etc/nginx/nimvor-dbtools.d"
)

// RuntimesDir holds extra language runtimes (Node.js, Python) that NimVor
// installs side by side, each under <kind>/<version>, so a website's
// workers can run on a chosen version without touching the system packages.
const RuntimesDir = "/opt/nimvor/runtimes"

// TrashDir is the name of the trash folder NimVor keeps inside the folder
// that holds the data it removes (the websites root, the mail root).
const TrashDir = ".nimvor-trash"

// MoveToTrash moves path into <parent>/.nimvor-trash/<name>-<time>, a root-only
// folder on the same filesystem as the data, so the move is a rename (the
// websites or mail may be on their own disk) and keeps owners, modes and
// security labels. It returns the new location.
func (e *Env) MoveToTrash(path, parent, name string) (string, error) {
	trash := filepath.Join(parent, TrashDir)
	if _, err := e.Writer.MkdirAll(trash, 0o700, agentfs.RootOwner); err != nil {
		return "", err
	}
	dest := filepath.Join(trash, name+"-"+e.Now().Format("20060102T150405Z"))
	return dest, e.Writer.Rename(path, dest)
}

// webConfig serialises changes to the web server configuration (Nginx
// sites, PHP-FPM pools and the reloads that load them). Each change writes
// its files, validates the whole configuration (nginx -t, php-fpm -t) and
// reloads or rolls back; two at once could each see the other's half-written
// files and fail, or roll back, for no reason of their own.
var webConfig sync.Mutex

// LockWebConfig takes the web configuration lock; call the result to release
// it. Taken by action handlers (and jobs), never by the helpers they call.
func (e *Env) LockWebConfig() func() {
	webConfig.Lock()
	return webConfig.Unlock
}
