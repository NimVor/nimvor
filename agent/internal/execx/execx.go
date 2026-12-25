// Package execx runs a fixed allowlist of system binaries.
//
// Callers name a command ID; the Runner maps it to an absolute binary path
// discovered at start-up and passes arguments directly (no shell parsing).
// The only shell available is /bin/sh as an unprivileged account (UID ≥ 1000)
// — used for user-defined cron jobs, workers and deploy hooks, which by
// definition are commands the site owner chose to run as themselves.
package execx

import (
	"bytes"
	"context"
	"crypto/rand"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"net"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strings"
	"sync"
	"syscall"
	"time"
)

// ErrNotAllowed is returned for commands outside the allowlist.
var ErrNotAllowed = errors.New("command is not allowed")

// ErrUnavailable is returned when an allowed binary is not installed.
var ErrUnavailable = errors.New("command is not installed")

// Credential runs a command as another account.
type Credential struct {
	UID    uint32
	GID    uint32
	Groups []uint32
	Home   string
	// Slice runs the command in the account's slice (resource limits).
	Slice string
	// Capabilities (root only, see Opts.Capabilities) is the unit's
	// capability bounding set instead of none.
	Capabilities []string
	// Package runs a package transaction as root outside the agent's
	// sandbox (see packages.go).
	Package bool
	// Unconfined runs the command as root in a transient unit without NoNewPrivileges (see unconfined).
	Unconfined bool
	// KeepChildren (with Unconfined) leaves processes the command started running when it ends (see keepsChildren).
	KeepChildren bool
}

// Opts customises a single run.
type Opts struct {
	Stdin  io.Reader
	Env    []string // extra KEY=value entries
	Dir    string
	As     *Credential
	Output io.Writer // receives combined output as it is produced
	// Stdout, when set, receives raw standard output (not captured); the
	// returned bytes and Output then only contain standard error.
	Stdout io.Writer
	// Timeout overrides the runner default; a negative value disables the
	// per-command timeout (the caller's context still applies).
	Timeout time.Duration
	// Capabilities runs the command as root in a transient unit started by
	// PID 1 whose capability bounding set is exactly these: for the few
	// commands that need a capability the agent itself does not hold
	// (CAP_SYS_ADMIN for disk quotas). Only the commands in
	// PrivilegedCommands may, only with PrivilegedCapabilities, never with
	// As. The agent's own capability set is unchanged.
	Capabilities []string
}

// PrivilegedCommands may run with Opts.Capabilities.
var PrivilegedCommands = map[string]bool{"setquota": true, "repquota": true, "quotaon": true, "quotacheck": true, "mount": true, "sysctl": true, "nimvor-agent": true, "strace": true, "swapon": true, "swapoff": true}

// PrivilegedCapabilities are the capabilities Opts.Capabilities may name.
var PrivilegedCapabilities = map[string]bool{"CAP_SYS_ADMIN": true, "CAP_DAC_READ_SEARCH": true, "CAP_SYS_PTRACE": true, "CAP_NET_ADMIN": true, "CAP_LINUX_IMMUTABLE": true}

// unconfinedCommands switch to another user themselves, which the agent's own sandbox cannot allow: on
// Ubuntu 24.04 (systemd 255) a service with NoNewPrivileges=yes never holds CAP_SETUID, not even in a
// transient unit of its own, so "postfix check" and "postfix reload" (which checks first) failed with
// "postsuper: fatal: setuid(114): Operation not permitted". Like a package transaction (packages.go) they run
// as root in a transient unit started by PID 1, without NoNewPrivileges, as "sudo postfix reload" would. Only
// these exact commands: postfix with one of the arguments below, nothing else.
func unconfined(id string, args []string) bool {
	switch id {
	case "postfix":
		if len(args) != 1 {
			return false
		}
		switch args[0] {
		case "check", "reload", "start", "flush":
			return true
		}
		return false
	// Live kernel patching (livepatch.go in sysmgr): reading the state of the patch service and giving it or KernelCare its
	// key. They talk to root-only sockets, so they run as root like a package transaction. Only these exact shapes; a key or
	// token must look like one. NimVor never installs, downloads or removes a provider's client (no snap, apt, dnf or
	// installer script): the administrator does, following the provider's own instructions.
	case "canonical-livepatch":
		return (len(args) == 1 && args[0] == "status") || (len(args) == 2 && args[0] == "enable" && livepatchToken.MatchString(args[1]))
	case "kcarectl":
		if len(args) == 1 {
			return args[0] == "--info" || args[0] == "--update" || args[0] == "--uname"
		}
		return len(args) == 2 && args[0] == "--register" && livepatchToken.MatchString(args[1])
	case "kpatch":
		return len(args) == 1 && args[0] == "list"
	case "docker", "podman":
		return containerAllowed(id, args)
	}
	return false
}

// livepatchToken is what a Livepatch token or a KernelCare key looks like: letters, digits, "-" and "_" only, so it
// can never be read as an option or carry anything else.
var livepatchToken = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_-]{7,127}$`)

// SysctlFile is the only file sysctl may load with added capabilities
// (the security overview's kernel settings).
const SysctlFile = "/etc/sysctl.d/90-nimvor-hardening.conf"

var (
	sysctlSetRe   = regexp.MustCompile(`^(kernel|fs|net)\.[a-z0-9_.]{1,80}=-?[0-9]{1,10}$`)
	remountOptRe  = regexp.MustCompile(`^(usrquota|grpquota|prjquota|usrjquota=aquota\.user|grpjquota=aquota\.group|jqfmt=vfsv[01]|hidepid=[02]|gid=[0-9]{1,10})$`)
	mountTargetRe = regexp.MustCompile(`^/[A-Za-z0-9._/-]*$`)
	pidRe         = regexp.MustCompile(`^[1-9][0-9]{0,9}$`)
)

// privilegedArgs: what the commands run with added capabilities may be
// given (they run as root with CAP_SYS_ADMIN): sysctl only loads NimVor's
// file or sets one numeric kernel value; mount only remounts with quota or
// /proc visibility options.
func privilegedArgs(id string, args []string) bool {
	switch id {
	case "sysctl":
		return (len(args) == 2 && args[0] == "-p" && args[1] == SysctlFile) || (len(args) == 2 && args[0] == "-w" && sysctlSetRe.MatchString(args[1]))
	case "swapon", "swapoff":
		// Only the two swap files NimVor manages (swapmgr).
		return len(args) == 1 && (args[0] == "/swapfile" || args[0] == "/swap.img")
	case "nimvor-agent":
		// The process manager's read-only scan modes only.
		return (len(args) == 1 && args[0] == "-proc-scan") || (len(args) == 2 && args[0] == "-proc-detail" && pidRe.MatchString(args[1]))
	case "strace":
		// Watching one process (the process manager's trace) only.
		return len(args) == 7 && strings.Join(args[:6], " ") == "-f -tt -qq -s 200 -p" && pidRe.MatchString(args[6])
	case "mount":
		if len(args) != 3 || args[0] != "-o" || !strings.HasPrefix(args[1], "remount,") || !mountTargetRe.MatchString(args[2]) || strings.Contains(args[2], "..") {
			return false
		}
		for _, o := range strings.Split(strings.TrimPrefix(args[1], "remount,"), ",") {
			if !remountOptRe.MatchString(o) {
				return false
			}
		}
		return true
	}
	return true
}

// Runner executes allowlisted commands.
type Runner interface {
	Run(ctx context.Context, id string, args ...string) ([]byte, error)
	RunWith(ctx context.Context, id string, o Opts, args ...string) ([]byte, error)
	Available(id string) bool
}

// maxOutput bounds captured output (1 MiB); streaming Output is unbounded.
const maxOutput = 1 << 20

// defaultCandidates maps command IDs to candidate absolute paths.
var defaultCandidates = map[string][]string{
	"systemctl":   {"/usr/bin/systemctl", "/bin/systemctl"},
	"systemd-run": {"/usr/bin/systemd-run", "/bin/systemd-run"},
	// The agent itself (the process manager's privileged scan).
	"nimvor-agent": {"/usr/local/bin/nimvor-agent"},
	"strace":       {"/usr/bin/strace"},
	"journalctl":   {"/usr/bin/journalctl", "/bin/journalctl"},
	"nginx":        {"/usr/sbin/nginx", "/usr/bin/nginx"},
	// Local name resolution (localdns): configuration test of dnsmasq only.
	"dnsmasq": {"/usr/sbin/dnsmasq", "/usr/bin/dnsmasq"},
	// What the system really answers for a name (nsswitch: hosts file, resolver), read-only.
	"getent": {"/usr/bin/getent", "/bin/getent"},
	// Web servers other than Nginx: version probes only (webserver package).
	"apache2":    {"/usr/sbin/apache2"},
	"apache2ctl": {"/usr/sbin/apache2ctl"},
	"httpd":      {"/usr/sbin/httpd"},
	// Which process listens on a port (read-only).
	"ss": {"/usr/bin/ss", "/usr/sbin/ss", "/bin/ss", "/sbin/ss"},
	"ip": {"/usr/sbin/ip", "/sbin/ip", "/usr/bin/ip", "/bin/ip"},
	// PAM's password checker (web terminal sign-in; password on stdin).
	"unix_chkpwd": {"/usr/sbin/unix_chkpwd", "/sbin/unix_chkpwd"},
	// Live kernel patching: KernelCare, Canonical Livepatch (a snap), kpatch.
	"kcarectl":            {"/usr/bin/kcarectl"},
	"canonical-livepatch": {"/snap/bin/canonical-livepatch", "/usr/bin/canonical-livepatch"},
	"kpatch":              {"/usr/sbin/kpatch", "/usr/bin/kpatch"},
	"mysqld":              {"/usr/sbin/mysqld", "/usr/bin/mysqld", "/usr/libexec/mysqld"},
	"mariadbd":            {"/usr/sbin/mariadbd", "/usr/bin/mariadbd", "/usr/libexec/mariadbd"},
	"mysql":               {"/usr/bin/mariadb", "/usr/bin/mysql"},
	"mysqldump":           {"/usr/bin/mariadb-dump", "/usr/bin/mysqldump"},
	"mongosh":             {"/usr/bin/mongosh", "/usr/local/bin/mongosh"},
	// A headless browser that takes the picture of a website's home page (shotmgr). Not Ubuntu's chromium-browser:
	// that is a shim for a snap, which cannot run in a service's sandbox.
	"chrome": {"/usr/bin/google-chrome-stable", "/usr/bin/google-chrome", "/usr/bin/chromium", "/usr/lib64/chromium-browser/chromium-browser"},
	// PostgreSQL: the client (the postgres account's bootstrap), readiness probe and the RHEL cluster initialiser.
	"psql":             {"/usr/bin/psql", "/usr/pgsql-16/bin/psql", "/usr/pgsql-15/bin/psql", "/usr/pgsql-14/bin/psql"},
	"pg_isready":       {"/usr/bin/pg_isready", "/usr/pgsql-16/bin/pg_isready", "/usr/pgsql-15/bin/pg_isready", "/usr/pgsql-14/bin/pg_isready"},
	"postgresql-setup": {"/usr/bin/postgresql-setup"},
	"pg_dump":          {"/usr/bin/pg_dump", "/usr/pgsql-16/bin/pg_dump", "/usr/pgsql-15/bin/pg_dump", "/usr/pgsql-14/bin/pg_dump"},
	"pg_restore":       {"/usr/bin/pg_restore", "/usr/pgsql-16/bin/pg_restore", "/usr/pgsql-15/bin/pg_restore", "/usr/pgsql-14/bin/pg_restore"},
	"mongodump":        {"/usr/bin/mongodump", "/usr/local/bin/mongodump"},
	"mongorestore":     {"/usr/bin/mongorestore", "/usr/local/bin/mongorestore"},
	// Valkey (RHEL 10) replaces Redis with the same protocol and options.
	"redis-server": {"/usr/bin/redis-server", "/usr/sbin/redis-server", "/usr/bin/valkey-server"},
	"redis-cli":    {"/usr/bin/redis-cli", "/usr/bin/valkey-cli"},
	"mysqladmin":   {"/usr/bin/mysqladmin", "/usr/bin/mariadb-admin"},
	"useradd":      {"/usr/sbin/useradd"},
	"userdel":      {"/usr/sbin/userdel"},
	"usermod":      {"/usr/sbin/usermod"},
	"groupadd":     {"/usr/sbin/groupadd"},
	"gpasswd":      {"/usr/bin/gpasswd"},
	"certbot":      {"/usr/bin/certbot", "/snap/bin/certbot"},
	// The system certificate trust store (localca): Debian/Ubuntu and RHEL-family tools, fixed arguments only.
	"update-ca-certificates": {"/usr/sbin/update-ca-certificates", "/usr/bin/update-ca-certificates"},
	"update-ca-trust":        {"/usr/bin/update-ca-trust", "/usr/sbin/update-ca-trust"},
	"git":                    {"/usr/bin/git"},
	"ssh-keygen":             {"/usr/bin/ssh-keygen"},
	"ssh-keyscan":            {"/usr/bin/ssh-keyscan"},
	"pure-pw":                {"/usr/bin/pure-pw", "/usr/sbin/pure-pw"},
	"chpasswd":               {"/usr/sbin/chpasswd"},
	"named-checkconf":        {"/usr/bin/named-checkconf", "/usr/sbin/named-checkconf"},
	"named-checkzone":        {"/usr/bin/named-checkzone", "/usr/sbin/named-checkzone"},
	"rndc":                   {"/usr/sbin/rndc"},
	"named":                  {"/usr/sbin/named"},
	"apparmor_parser":        {"/usr/sbin/apparmor_parser", "/sbin/apparmor_parser"},
	"dnssec-dsfromkey":       {"/usr/bin/dnssec-dsfromkey", "/usr/sbin/dnssec-dsfromkey"},
	"nsd-checkconf":          {"/usr/sbin/nsd-checkconf", "/usr/bin/nsd-checkconf"},
	"nsd-checkzone":          {"/usr/sbin/nsd-checkzone", "/usr/bin/nsd-checkzone"},
	"knotc":                  {"/usr/sbin/knotc", "/usr/bin/knotc"},
	"keymgr":                 {"/usr/sbin/keymgr", "/usr/bin/keymgr"},
	"kzonecheck":             {"/usr/bin/kzonecheck", "/usr/sbin/kzonecheck"},
	"pdnsutil":               {"/usr/bin/pdnsutil", "/usr/sbin/pdnsutil"},
	"pdns_control":           {"/usr/bin/pdns_control", "/usr/sbin/pdns_control"},
	"pdns_server":            {"/usr/sbin/pdns_server", "/usr/bin/pdns_server"},
	"postfix":                {"/usr/sbin/postfix"},
	"postconf":               {"/usr/sbin/postconf"},
	"postqueue":              {"/usr/sbin/postqueue"},
	"postsuper":              {"/usr/sbin/postsuper"},
	"postcat":                {"/usr/sbin/postcat"},
	"doveconf":               {"/usr/bin/doveconf"},
	"doveadm":                {"/usr/bin/doveadm"},
	"dovecot":                {"/usr/sbin/dovecot"},
	"sievec":                 {"/usr/bin/sievec"},
	"rspamadm":               {"/usr/bin/rspamadm"},
	"curl":                   {"/usr/bin/curl"},
	"ssh":                    {"/usr/bin/ssh"},
	"rsync":                  {"/usr/bin/rsync"},
	"apt-get":                {"/usr/bin/apt-get"},
	"debconf-set-selections": {"/usr/bin/debconf-set-selections"},
	"dnf":                    {"/usr/bin/dnf"},
	// Container runtimes (containers package): only the command lines of containerAllowed.
	"docker":               {"/usr/bin/docker"},
	"podman":               {"/usr/bin/podman"},
	"rpm":                  {"/usr/bin/rpm"},
	"needs-restarting":     {"/usr/bin/needs-restarting"},
	"firewall-cmd":         {"/usr/bin/firewall-cmd"},
	"firewall-offline-cmd": {"/usr/bin/firewall-offline-cmd"},
	"getenforce":           {"/usr/sbin/getenforce"},
	"restorecon":           {"/usr/sbin/restorecon", "/sbin/restorecon"},
	"semanage":             {"/usr/sbin/semanage"},
	"setsebool":            {"/usr/sbin/setsebool"},
	"getsebool":            {"/usr/sbin/getsebool"},
	"dpkg-query":           {"/usr/bin/dpkg-query"},
	"dpkg":                 {"/usr/bin/dpkg"},
	"phpenmod":             {"/usr/sbin/phpenmod"},
	"phpdismod":            {"/usr/sbin/phpdismod"},
	"apt-cache":            {"/usr/bin/apt-cache"},
	"ufw":                  {"/usr/sbin/ufw"},
	"fail2ban-client":      {"/usr/bin/fail2ban-client"},
	"sshd":                 {"/usr/sbin/sshd"},
	"hostnamectl":          {"/usr/bin/hostnamectl"},
	"timedatectl":          {"/usr/bin/timedatectl"},
	// Swap memory (swapmgr): the file is formatted without privileges, turned on and off with CAP_SYS_ADMIN.
	"mkswap":            {"/usr/sbin/mkswap", "/sbin/mkswap", "/usr/bin/mkswap"},
	"swapon":            {"/usr/sbin/swapon", "/sbin/swapon", "/usr/bin/swapon"},
	"swapoff":           {"/usr/sbin/swapoff", "/sbin/swapoff", "/usr/bin/swapoff"},
	"shutdown":          {"/usr/sbin/shutdown", "/sbin/shutdown"},
	"composer":          {"/usr/local/bin/composer", "/usr/bin/composer"},
	"sh":                {"/bin/sh", "/usr/bin/sh"},
	"tar":               {"/usr/bin/tar", "/bin/tar"},
	"perl":              {"/usr/bin/perl"},
	"clamscan":          {"/usr/bin/clamscan"},
	"ffmpeg":            {"/usr/bin/ffmpeg"},
	"dpkg-statoverride": {"/usr/bin/dpkg-statoverride"},
	// Disk quotas (the quota package); mount only remounts with quota
	// options, grubby adds the XFS root quota boot option.
	"setquota":   {"/usr/sbin/setquota", "/sbin/setquota"},
	"repquota":   {"/usr/sbin/repquota", "/sbin/repquota"},
	"quotaon":    {"/usr/sbin/quotaon", "/sbin/quotaon"},
	"quotacheck": {"/usr/sbin/quotacheck", "/sbin/quotacheck"},
	"mount":      {"/usr/bin/mount", "/bin/mount"},
	// Kernel settings of the security overview (privilegedArgs).
	"sysctl": {"/usr/sbin/sysctl", "/sbin/sysctl"},
	"grubby": {"/usr/sbin/grubby", "/sbin/grubby"},
	// Building the ModSecurity connector (only as NimVor's build account).
	"make": {"/usr/bin/make"},
	// SMTP restrictions: only NimVor's own table and rules file (checkArgs).
	"nft": {"/usr/sbin/nft", "/sbin/nft"},
	// Read-only: whether a packet filter NimVor does not manage (plain
	// iptables or nftables) lets a new SSH port in (checkArgs).
	"iptables":  {"/usr/sbin/iptables", "/sbin/iptables"},
	"ip6tables": {"/usr/sbin/ip6tables", "/sbin/ip6tables"},
	// Anti-intrusion: ACL entries that deny a program to an account, and
	// loading NimVor's audit rules (checkArgs).
	"setfacl":    {"/usr/bin/setfacl"},
	"augenrules": {"/usr/sbin/augenrules", "/sbin/augenrules"},
}

// NftRulesFile, NftHulkFile and NftEgressFile are the only files nft may
// load (SMTP restrictions; brute force protection blocks; website
// accounts' outgoing connections).
const (
	NftRulesFile  = "/etc/nimvor/smtp-restrict.nft"
	NftHulkFile   = "/etc/nimvor/hulk.nft"
	NftEgressFile = "/etc/nimvor/egress.nft"
	// NftFloodFile: the firewall's flood and connection limits (Security →
	// Firewall → Protection), loaded by its own unit.
	NftFloodFile = "/etc/nimvor/flood.nft"
	// NftTenantFile: tenant container applications' local ports, open to the web server only.
	NftTenantFile = "/etc/nimvor/tenants.nft"
)

// nftAllowed are the only nft command lines NimVor runs.
func nftAllowed(args []string) bool {
	switch strings.Join(args, " ") {
	case "-c -f " + NftRulesFile, "-f " + NftRulesFile, "list table inet nimvor_smtp", "delete table inet nimvor_smtp", "--version",
		"-c -f " + NftHulkFile, "-f " + NftHulkFile, "list table inet nimvor_hulk", "delete table inet nimvor_hulk",
		"-c -f " + NftEgressFile, "-f " + NftEgressFile, "list table inet nimvor_egress", "delete table inet nimvor_egress",
		"-c -f " + NftFloodFile, "list table inet nimvor_flood",
		"-c -f " + NftTenantFile, "-f " + NftTenantFile, "list table inet nimvor_tenants", "delete table inet nimvor_tenants",
		"list ruleset":
		return true
	}
	return false
}

var setfaclUser = regexp.MustCompile(`^[a-z_][a-z0-9_.-]{0,31}\$?$`)

// setfaclAllowed are the only setfacl command lines NimVor runs: deny one
// account the use of one program ("-m u:NAME:--- /path"), or take that entry
// away again ("-x u:NAME /path"). The path is absolute, without "..", and
// in a system program directory.
func setfaclAllowed(args []string) bool {
	if len(args) != 3 || !strings.HasPrefix(args[1], "u:") {
		return false
	}
	spec := strings.TrimPrefix(args[1], "u:")
	switch args[0] {
	case "-m":
		if !strings.HasSuffix(spec, ":---") {
			return false
		}
		spec = strings.TrimSuffix(spec, ":---")
	case "-x":
	default:
		return false
	}
	if !setfaclUser.MatchString(spec) || spec == "root" {
		return false
	}
	p := args[2]
	if !filepath.IsAbs(p) || filepath.Clean(p) != p || strings.ContainsAny(p, "\x00\n\r") {
		return false
	}
	for _, d := range []string{"/usr/", "/bin/", "/sbin/", "/opt/"} {
		if strings.HasPrefix(p, d) {
			return true
		}
	}
	return false
}

// Versioned PHP binaries are resolved on demand ("php8.3", "php-fpm8.3").
var (
	phpID    = regexp.MustCompile(`^php[5-9]\.[0-9]{1,2}$`)
	phpFPMID = regexp.MustCompile(`^php-fpm[5-9]\.[0-9]{1,2}$`)
)

// SystemRunner is the production Runner.
type SystemRunner struct {
	mu      sync.RWMutex
	paths   map[string]string
	timeout time.Duration
}

// NewSystemRunner resolves the allowlist against the host filesystem.
func NewSystemRunner(timeout time.Duration) *SystemRunner {
	r := &SystemRunner{paths: map[string]string{}, timeout: timeout}
	for id, cands := range defaultCandidates {
		if p := firstExecutable(cands); p != "" {
			r.paths[id] = p
		}
	}
	return r
}

func isExecutable(p string) bool {
	info, err := os.Stat(p)
	return err == nil && info.Mode().IsRegular() && info.Mode()&0o111 != 0
}

func firstExecutable(cands []string) string {
	for _, c := range cands {
		if isExecutable(c) {
			return c
		}
	}
	return ""
}

// path returns the allowlisted command's binary. The allowlist is looked up
// again when the binary is not where it was: a program installed after the
// agent started (firewalld or UFW from the Packages page, ClamAV, …) is
// found without restarting the agent, and one removed is reported missing.
func (r *SystemRunner) path(id string) (string, bool) {
	cands, known := defaultCandidates[id]
	r.mu.RLock()
	p, ok := r.paths[id]
	r.mu.RUnlock()
	if ok && (!known || isExecutable(p)) {
		return p, true
	}
	if !known {
		return "", false
	}
	p = firstExecutable(cands)
	r.mu.Lock()
	defer r.mu.Unlock()
	if p == "" {
		delete(r.paths, id)
		return "", false
	}
	r.paths[id] = p
	return p, true
}

func (r *SystemRunner) resolve(id string) (string, error) {
	if p, ok := r.path(id); ok {
		return p, nil
	}
	switch {
	case phpID.MatchString(id):
		// Debian: /usr/bin/php8.3; RHEL with Remi: /opt/remi/php83/root/usr/bin/php.
		remi := "/opt/remi/php" + strings.ReplaceAll(strings.TrimPrefix(id, "php"), ".", "") + "/root/usr"
		if p := firstExecutable([]string{"/usr/bin/" + id, remi + "/bin/php"}); p != "" {
			return p, nil
		}
		return "", fmt.Errorf("%w: %s", ErrUnavailable, id)
	case phpFPMID.MatchString(id):
		remi := "/opt/remi/php" + strings.ReplaceAll(strings.TrimPrefix(id, "php-fpm"), ".", "") + "/root/usr"
		if p := firstExecutable([]string{"/usr/sbin/" + id, remi + "/sbin/php-fpm"}); p != "" {
			return p, nil
		}
		return "", fmt.Errorf("%w: %s", ErrUnavailable, id)
	}
	if _, known := defaultCandidates[id]; known {
		return "", fmt.Errorf("%w: %s", ErrUnavailable, id)
	}
	return "", fmt.Errorf("%w: %s", ErrNotAllowed, id)
}

func (r *SystemRunner) mustPath(id string) string {
	p, _ := r.path(id)
	return p
}

// Available reports whether the command is allowlisted and installed.
func (r *SystemRunner) Available(id string) bool {
	_, err := r.resolve(id)
	return err == nil
}

// Run executes the command as the agent with a minimal environment.
func (r *SystemRunner) Run(ctx context.Context, id string, args ...string) ([]byte, error) {
	return r.RunWith(ctx, id, Opts{}, args...)
}

// RunWith executes the command with options.
func (r *SystemRunner) RunWith(ctx context.Context, id string, o Opts, args ...string) ([]byte, error) {
	bin, err := r.resolve(id)
	if err != nil {
		return nil, err
	}
	if err := checkArgs(id, o, args); err != nil {
		return nil, err
	}
	timeout := r.timeout
	if o.Timeout != 0 {
		timeout = o.Timeout
	}
	if timeout > 0 {
		var cancel context.CancelFunc
		ctx, cancel = context.WithTimeout(ctx, timeout)
		defer cancel()
	}
	env := append([]string{}, baseEnv...)
	home := "/root"
	if o.As != nil {
		home = o.As.Home
	}
	env = append(env, "HOME="+home)
	env = append(env, o.Env...)
	dir := "/"
	if o.Dir != "" {
		dir = o.Dir
	}
	if o.As == nil && len(o.Capabilities) == 0 && PackageTransaction(id, args) {
		// One package transaction at a time, also across agent restarts.
		release, err := acquirePackageSlot(ctx, o.Output)
		if err != nil {
			return nil, err
		}
		defer release()
		if r.transient() {
			if err := r.waitPackageUnits(ctx, o.Output); err != nil {
				return nil, err
			}
			o.As = &Credential{Home: "/root", Package: true}
			return r.runTransient(ctx, bin, dir, env, o, timeout, args)
		}
		// No systemd (development containers): no sandbox to leave.
	}
	var cmd *exec.Cmd
	switch {
	case o.As == nil && len(o.Capabilities) == 0 && unconfined(id, args) && r.transient():
		o.As = &Credential{Home: "/root", Unconfined: true, KeepChildren: keepsChildren(id, args)}
		return r.runTransient(ctx, bin, dir, env, o, timeout, args)
	case len(o.Capabilities) > 0 && r.transient():
		// Through PID 1: the agent keeps its own narrow capability set.
		o.As = &Credential{Home: "/root", Capabilities: o.Capabilities}
		return r.runTransient(ctx, bin, dir, env, o, timeout, args)
	case o.As != nil && r.transient():
		// The agent never changes its own credentials: PID 1 starts the
		// command as the account in a transient, confined unit. Under the
		// agent's NoNewPrivileges=yes sandbox it could not switch UIDs
		// itself (F-16).
		return r.runTransient(ctx, bin, dir, env, o, timeout, args)
	case o.As != nil:
		// No systemd (development containers): switch credentials in the
		// child directly.
		cmd = exec.CommandContext(ctx, bin, args...)
		cmd.Env = env
		cmd.Dir = dir
		cmd.SysProcAttr = &syscall.SysProcAttr{Credential: &syscall.Credential{Uid: o.As.UID, Gid: o.As.GID, Groups: o.As.Groups}, Setsid: true}
	default:
		cmd = exec.CommandContext(ctx, bin, args...)
		cmd.Env = env
		cmd.Dir = dir
		cmd.SysProcAttr = &syscall.SysProcAttr{Setsid: true}
	}
	cmd.Stdin = o.Stdin
	var buf limitedBuffer
	buf.limit = maxOutput
	var w io.Writer = &buf
	if o.Output != nil {
		w = io.MultiWriter(&buf, o.Output)
	}
	cmd.Stdout = w
	cmd.Stderr = w
	if o.Stdout != nil {
		cmd.Stdout = o.Stdout
	}
	cmd.WaitDelay = 5 * time.Second
	err = cmd.Run()
	return buf.Bytes(), err
}

var baseEnv = []string{"PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin", "LANG=C.UTF-8", "LC_ALL=C.UTF-8", "SYSTEMD_PAGER=", "SYSTEMD_COLORS=0", "DEBIAN_FRONTEND=noninteractive"}

// transient reports whether commands as other accounts go through PID 1.
func (r *SystemRunner) transient() bool {
	if _, ok := r.path("systemd-run"); !ok {
		return false
	}
	_, err := os.Stat("/run/systemd/system")
	return err == nil
}

func transientUnit() string {
	var b [8]byte
	_, _ = rand.Read(b[:])
	return "nimvor-run-" + hex.EncodeToString(b[:]) + ".service"
}

// transientHardening confines commands run as a website account: no
// capabilities at all, no privilege gain through setuid binaries, the
// system read-only and no kernel or clock changes. /tmp is the host's, as
// for the site's PHP-FPM pool and cron jobs (a private one would hide
// paths callers pass in).
//
// RestrictSUIDSGID is deliberately not set: its seccomp filter answers
// openat2() with ENOSYS, and tar 1.35 on Ubuntu 26.04 (systemd 259)
// extracts with openat2(RESOLVE_BENEATH) without falling back, so every
// restore failed. It only stops the account creating setuid/setgid files,
// which the account can do anyway through SFTP, PHP-FPM or cron, and which
// grant nothing inside the unit (NoNewPrivileges). Archives extracted as
// the account have setuid/setgid bits removed afterwards (host.StripSetID).
var transientHardening = []string{
	"NoNewPrivileges=yes",
	"CapabilityBoundingSet=",
	"ProtectSystem=full",
	"ProtectKernelTunables=yes",
	"ProtectKernelModules=yes",
	"ProtectKernelLogs=yes",
	"ProtectControlGroups=yes",
	"ProtectClock=yes",
	"RestrictRealtime=yes",
	"LockPersonality=yes",
	"KillMode=control-group",
	"TimeoutStopSec=5",
}

// unconfinedHardening: only what cannot affect the command (see unconfined).
var unconfinedHardening = []string{"KillMode=control-group", "TimeoutStopSec=5"}

// detachedHardening is for a command whose job is to leave a process behind: only the command itself is stopped with
// the unit.
var detachedHardening = []string{"KillMode=process", "TimeoutStopSec=5"}

// keepsChildren: Podman has no daemon, so starting a container leaves its monitor (conmon) running, in the unit that
// started it. Ending the unit with KillMode=control-group killed the monitor while the container ran on, and the next
// stop failed with "conmon process killed" and lost the exit code. Docker's daemon owns its containers, so nothing
// else needs this.
func keepsChildren(id string, args []string) bool {
	return id == "podman" && len(args) > 0 && (args[0] == "start" || args[0] == "restart")
}

// PrivilegedHardening confines a root command given capabilities (see
// Opts.Capabilities): only those capabilities, no privilege gain through
// setuid binaries, and no private mount namespace (a quota remount must
// change the system's mount, not a copy).
func PrivilegedHardening(caps []string) []string {
	return []string{
		"NoNewPrivileges=yes",
		"CapabilityBoundingSet=" + strings.Join(caps, " "),
		"RestrictRealtime=yes",
		"LockPersonality=yes",
		"KillMode=control-group",
		"TimeoutStopSec=5",
	}
}

// TransientHardening is the sandbox of commands run as an account (a
// copy; the web terminal applies it to its sessions too).
func TransientHardening() []string { return append([]string(nil), transientHardening...) }

// pipeWrapper runs as the account inside the unit: it opens the named
// pipes (after systemd has dropped to the account, so neither PID 1 nor
// root opens them) and replaces itself with the command. Its arguments are
// the stdin, stdout and stderr paths, then the command.
const pipeWrapper = `i=$1 o=$2 e=$3; shift 3; exec "$@" <"$i" >"$o" 2>"$e"`

// TransientArgs builds the systemd-run arguments that start bin as the
// account through sh (the pipe wrapper). Standard input, output and error
// are named pipes the wrapper opens (stdin "" means /dev/null): passing
// the agent's descriptors over D-Bus (--pipe) is refused by SELinux on
// RHEL, and so is PID 1 opening them (StandardOutput=file:). systemd-run
// --wait exits with the command's status.
func TransientArgs(unit, sh, bin, dir string, env []string, as Credential, timeout time.Duration, stdin, stdout, stderr string, binds []string, args []string) []string {
	a := []string{"--quiet", "--wait", "--collect", "--service-type=exec", "--unit=" + unit,
		fmt.Sprintf("--uid=%d", as.UID), fmt.Sprintf("--gid=%d", as.GID), "--working-directory=" + dir,
		"--property=StandardInput=null"}
	if stdin == "" {
		stdin = "/dev/null"
	}
	if len(as.Groups) > 0 {
		g := make([]string, len(as.Groups))
		for i, id := range as.Groups {
			g[i] = fmt.Sprint(id)
		}
		a = append(a, "--property=SupplementaryGroups="+strings.Join(g, " "))
	}
	hardening := transientHardening
	switch {
	case as.Package:
		hardening = packageHardening
		binds = nil
	case as.Unconfined:
		hardening = unconfinedHardening
		if as.KeepChildren {
			hardening = detachedHardening
		}
		binds = nil
	case len(as.Capabilities) > 0:
		hardening = PrivilegedHardening(as.Capabilities)
		binds = nil
	}
	// systemd names a transient unit after its whole command line unless told otherwise, and that name is shown by
	// "systemctl status" and written to the journal for anyone allowed to read them. Arguments can hold a token, a key or a
	// password, so the name is fixed: the program only, never its arguments.
	desc := "NimVor: " + filepath.Base(bin)
	if as.Package {
		desc = "NimVor package transaction"
	}
	a = append(a, "--description="+desc)
	for _, p := range hardening {
		a = append(a, "--property="+p)
	}
	if as.Slice != "" {
		a = append(a, "--slice="+as.Slice)
	}
	if timeout > 0 {
		// A backstop only: the agent's own deadline stops the unit first and
		// reports the timeout (when systemd stops it, systemd-run --wait can
		// exit 0 for the SIGTERM).
		a = append(a, fmt.Sprintf("--property=RuntimeMaxSec=%d", int((timeout+time.Second-1)/time.Second)+10))
	}
	for _, b := range binds {
		a = append(a, "--property=BindReadOnlyPaths="+b)
	}
	for _, e := range env {
		a = append(a, "--setenv="+e)
	}
	a = append(a, "--", sh, "-c", pipeWrapper, "nimvor-run", stdin, stdout, stderr, bin)
	a = append(a, args...)
	for i := len(a) - len(args) - 7; i < len(a); i++ {
		// systemd expands $VAR in command lines; "$$" is a literal "$".
		a[i] = strings.ReplaceAll(a[i], "$", "$$")
	}
	return a
}

// SendmailShim is NimVor's sendmail program (the agent binary, which
// behaves as sendmail when started under that name). Inside the units of
// commands run as an account it replaces the distribution's sendmail:
// Postfix's hands mail to setgid postdrop, which cannot work under
// NoNewPrivileges and retries forever (F-25). Empty: no replacement.
var SendmailShim string

// sendmailPaths are where programs look for sendmail.
var sendmailPaths = []string{"/usr/sbin/sendmail", "/usr/lib/sendmail", "/usr/bin/sendmail"}

// sendmailBinds mounts SendmailShim over each sendmail on this machine
// (inside the unit only; the files themselves are not changed). Paths that
// lead to the same file are mounted once.
func sendmailBinds() []string {
	if SendmailShim == "" {
		return nil
	}
	var binds []string
	seen := map[string]bool{}
	for _, p := range sendmailPaths {
		real, err := filepath.EvalSymlinks(p)
		if err != nil || seen[real] {
			continue
		}
		if fi, err := os.Stat(real); err != nil || !fi.Mode().IsRegular() {
			continue
		}
		seen[real] = true
		binds = append(binds, SendmailShim+":"+real)
	}
	return binds
}

// RunDir holds the named pipes of commands run as other accounts. Each
// command gets its own root-owned directory (0711) that no account can
// list or change; only its pipes (0600) belong to the account, which can
// open them but never rename or replace them. RunDir is outside the
// agent's runtime directory, which website accounts cannot enter.
var RunDir = "/run/nimvor-run"

// runTransient runs bin as o.As in a transient unit, streaming standard
// input and output through named pipes in RunDir.
func (r *SystemRunner) runTransient(ctx context.Context, bin, dir string, env []string, o Opts, timeout time.Duration, args []string) ([]byte, error) {
	sh, err := r.resolve("sh")
	if err != nil {
		return nil, err
	}
	if err := os.MkdirAll(RunDir, 0o711); err != nil {
		return nil, err
	}
	if err := os.Chmod(RunDir, 0o711); err != nil {
		return nil, err
	}
	tmp, err := os.MkdirTemp(RunDir, "run-")
	if err != nil {
		return nil, err
	}
	defer os.RemoveAll(tmp)
	if err := os.Chmod(tmp, 0o711); err != nil {
		return nil, err
	}
	in, out, errp := "", filepath.Join(tmp, "out"), filepath.Join(tmp, "err")
	if o.Stdin != nil {
		in = filepath.Join(tmp, "in")
	}
	for _, f := range []string{in, out, errp} {
		if f != "" {
			if err := syscall.Mkfifo(f, 0o600); err != nil {
				return nil, err
			}
			if err := os.Lchown(f, int(o.As.UID), int(o.As.GID)); err != nil {
				return nil, err
			}
		}
	}
	var buf limitedBuffer
	buf.limit = maxOutput
	var w io.Writer = &buf
	if o.Output != nil {
		w = io.MultiWriter(&buf, o.Output)
	}
	w = &lockedWriter{w: w}
	// A package transaction's output keeps being read after the agent
	// stops waiting (a closed pipe would kill dpkg or rpm half-way), into
	// nothing once detached.
	dw := &detachWriter{w: w}
	if o.As.Package {
		w = dw
	}
	stdout := w
	if o.Stdout != nil {
		stdout = o.Stdout
	}
	unit := transientUnit()
	if o.As.Package {
		unit = PackageUnitPrefix + strings.TrimPrefix(unit, "nimvor-run-")
	}
	cmd := exec.CommandContext(ctx, r.mustPath("systemd-run"), TransientArgs(unit, sh, bin, dir, env, *o.As, timeout, in, out, errp, sendmailBinds(), args)...)
	cmd.Env = baseEnv
	cmd.SysProcAttr = &syscall.SysProcAttr{Setsid: true}
	cmd.Stdout, cmd.Stderr = w, w // systemd-run's own messages
	cmd.Cancel = func() error {
		if o.As.Package {
			// Never stop a package transaction half-way (a broken dpkg or
			// RPM state is worse than a late one): the unit finishes on
			// its own, and the next transaction waits for it.
			return cmd.Process.Kill()
		}
		// Stopping systemd-run alone would leave the unit running.
		if sc, ok := r.path("systemctl"); ok {
			stop := exec.Command(sc, "stop", "--no-block", unit)
			stop.Env = baseEnv
			_ = stop.Run()
		}
		return cmd.Process.Kill()
	}
	cmd.WaitDelay = 5 * time.Second
	var wg sync.WaitGroup
	// Each goroutine blocks opening its end of a pipe until the command
	// opens the other; opened is closed once that open has returned.
	type pipe struct {
		path   string
		flag   int // the counterpart end, to release a goroutine
		opened chan struct{}
	}
	var pipes []pipe
	copyFrom := func(path string, dst io.Writer) {
		p := pipe{path, os.O_WRONLY | syscall.O_NONBLOCK, make(chan struct{})}
		pipes = append(pipes, p)
		wg.Add(1)
		go func() {
			defer wg.Done()
			f, err := openPipe(path, os.O_RDONLY)
			close(p.opened)
			if err == nil {
				io.Copy(dst, f)
				f.Close()
			}
		}()
	}
	copyFrom(out, stdout)
	copyFrom(errp, w)
	if in != "" {
		p := pipe{in, os.O_RDONLY | syscall.O_NONBLOCK, make(chan struct{})}
		pipes = append(pipes, p)
		wg.Add(1)
		go func() {
			defer wg.Done()
			f, err := openPipe(in, os.O_WRONLY)
			close(p.opened)
			if err == nil {
				io.Copy(f, o.Stdin)
				f.Close()
			}
		}()
	}
	runErr := cmd.Run()
	if runErr == nil && ctx.Err() != nil {
		runErr = fmt.Errorf("stopped: %w", ctx.Err())
	}
	if o.As.Package && ctx.Err() != nil {
		runErr = fmt.Errorf("stopped waiting; the package transaction continues in %s: %w", unit, ctx.Err())
	}
	// If the command never opened a pipe (it failed to start), release the
	// goroutine still waiting to open it: hold the other end open until its
	// open has returned. (A single open-and-close could come before the
	// goroutine's open and be missed.)
	for _, p := range pipes {
		releasePipe(p.path, p.flag, p.opened)
	}
	if o.As.Package && ctx.Err() != nil {
		dw.detach()
		return dw.snapshot(&buf), runErr
	}
	wg.Wait()
	return buf.Bytes(), runErr
}

// detachWriter forwards writes until detached, then discards them.
type detachWriter struct {
	mu       sync.Mutex
	w        io.Writer
	detached bool
}

func (d *detachWriter) Write(p []byte) (int, error) {
	d.mu.Lock()
	defer d.mu.Unlock()
	if d.detached {
		return len(p), nil
	}
	return d.w.Write(p)
}

func (d *detachWriter) detach() {
	d.mu.Lock()
	d.detached = true
	d.mu.Unlock()
}

// snapshot copies b once no more writes reach it.
func (d *detachWriter) snapshot(b *limitedBuffer) []byte {
	d.mu.Lock()
	defer d.mu.Unlock()
	return append([]byte(nil), b.Bytes()...)
}

// releasePipe opens the other end of a pipe (flag) until opened is
// closed, then closes it. Opening a pipe's write end without blocking
// fails until a reader is waiting, so that is retried.
func releasePipe(path string, flag int, opened <-chan struct{}) {
	deadline := time.After(5 * time.Second)
	for {
		select {
		case <-opened:
			return
		case <-deadline:
			return
		default:
		}
		if f, err := openPipe(path, flag); err == nil {
			select {
			case <-opened:
			case <-deadline:
			}
			f.Close()
			return
		}
		time.Sleep(10 * time.Millisecond)
	}
}

// openPipe opens one of the command's named pipes, never following a
// symbolic link and refusing anything that is not a pipe.
func openPipe(path string, flag int) (*os.File, error) {
	f, err := os.OpenFile(path, flag|syscall.O_NOFOLLOW, 0)
	if err != nil {
		return nil, err
	}
	if fi, err := f.Stat(); err != nil || fi.Mode()&os.ModeNamedPipe == 0 {
		f.Close()
		return nil, fmt.Errorf("%s is not a named pipe", path)
	}
	return f, nil
}

type lockedWriter struct {
	mu sync.Mutex
	w  io.Writer
}

func (l *lockedWriter) Write(p []byte) (int, error) {
	l.mu.Lock()
	defer l.mu.Unlock()
	return l.w.Write(p)
}

func checkArgs(id string, o Opts, args []string) error {
	for _, a := range args {
		if strings.ContainsRune(a, 0) || (id != "sh" && strings.ContainsAny(a, "\n\r")) {
			return fmt.Errorf("invalid argument for %s", id)
		}
	}
	for _, e := range o.Env {
		if !strings.Contains(e, "=") || strings.ContainsAny(e, "\x00\n") {
			return fmt.Errorf("invalid environment entry for %s", id)
		}
	}
	// A shell, perl (AWStats), tar (which reads and writes website files)
	// and clamscan (which reads untrusted files) only ever run as an
	// unprivileged account.
	if (id == "sh" || id == "perl" || id == "tar" || id == "clamscan" || id == "make" || id == "chrome") && (o.As == nil || o.As.UID < 1000 || o.As.GID < 1000) {
		return fmt.Errorf("%w: %s may only run as an unprivileged account", ErrNotAllowed, id)
	}
	if (id == "docker" || id == "podman") && !containerAllowed(id, args) {
		return containerErr(id, args)
	}
	if id == "nft" && !nftAllowed(args) {
		return fmt.Errorf("%w: nft %s", ErrNotAllowed, strings.Join(args, " "))
	}
	if (id == "iptables" || id == "ip6tables") && strings.Join(args, " ") != "-S INPUT" {
		return fmt.Errorf("%w: %s %s", ErrNotAllowed, id, strings.Join(args, " "))
	}
	if id == "setfacl" && !setfaclAllowed(args) {
		return fmt.Errorf("%w: setfacl %s", ErrNotAllowed, strings.Join(args, " "))
	}
	if id == "chrome" && !chromeAllowed(args) {
		return fmt.Errorf("%w: chrome %s", ErrNotAllowed, strings.Join(args, " "))
	}
	if id == "update-ca-certificates" && !(len(args) == 0 || (len(args) == 1 && args[0] == "--fresh")) {
		return fmt.Errorf("%w: update-ca-certificates %s", ErrNotAllowed, strings.Join(args, " "))
	}
	if id == "update-ca-trust" && strings.Join(args, " ") != "extract" {
		return fmt.Errorf("%w: update-ca-trust %s", ErrNotAllowed, strings.Join(args, " "))
	}
	if id == "augenrules" && strings.Join(args, " ") != "--load" {
		return fmt.Errorf("%w: augenrules %s", ErrNotAllowed, strings.Join(args, " "))
	}
	if len(o.Capabilities) > 0 {
		if !PrivilegedCommands[id] || o.As != nil {
			return fmt.Errorf("%w: %s may not run with added capabilities", ErrNotAllowed, id)
		}
		for _, c := range o.Capabilities {
			if !PrivilegedCapabilities[c] {
				return fmt.Errorf("%w: capability %s", ErrNotAllowed, c)
			}
		}
		if !privilegedArgs(id, args) {
			return fmt.Errorf("%w: %s %s", ErrNotAllowed, id, strings.Join(args, " "))
		}
	}
	return nil
}

type limitedBuffer struct {
	bytes.Buffer
	limit int
}

func (b *limitedBuffer) Write(p []byte) (int, error) {
	room := b.limit - b.Len()
	if room > 0 {
		if len(p) > room {
			b.Buffer.Write(p[:room])
		} else {
			b.Buffer.Write(p)
		}
	}
	return len(p), nil
}

// FakeRunner is a test double returning canned output keyed by
// "id arg1 arg2 ...".
type FakeRunner struct {
	Outputs map[string]string
	Errors  map[string]error
	Calls   []string
	Stdins  []string
	Opts    []Opts
	// Handler, when set, handles calls not found in Outputs.
	Handler func(id string, o Opts, args []string) (string, error)
	// Unavailable marks command IDs as not installed.
	Unavailable map[string]bool
	mu          sync.Mutex
}

// Available reports true if any output is registered for id (or a handler exists).
func (f *FakeRunner) Available(id string) bool {
	if f.Unavailable[id] {
		return false
	}
	if f.Handler != nil {
		return true
	}
	for k := range f.Outputs {
		if k == id || strings.HasPrefix(k, id+" ") {
			return true
		}
	}
	return false
}

// Run returns the canned output for the call.
func (f *FakeRunner) Run(ctx context.Context, id string, args ...string) ([]byte, error) {
	return f.RunWith(ctx, id, Opts{}, args...)
}

// RunWith records stdin/options and returns the canned output.
func (f *FakeRunner) RunWith(_ context.Context, id string, o Opts, args ...string) ([]byte, error) {
	if err := checkArgs(id, o, args); err != nil {
		return nil, err
	}
	f.mu.Lock()
	defer f.mu.Unlock()
	key := strings.TrimSpace(id + " " + strings.Join(args, " "))
	f.Calls = append(f.Calls, key)
	f.Opts = append(f.Opts, o)
	if o.Stdin != nil {
		b, _ := io.ReadAll(o.Stdin)
		f.Stdins = append(f.Stdins, string(b))
	}
	if err, ok := f.Errors[key]; ok {
		out := f.Outputs[key]
		if o.Output != nil {
			io.WriteString(o.Output, out)
		}
		return []byte(out), err
	}
	out, ok := f.Outputs[key]
	if !ok {
		if f.Handler != nil {
			s, err := f.Handler(id, o, args)
			if o.Stdout != nil {
				io.WriteString(o.Stdout, s)
				return nil, err
			}
			if o.Output != nil {
				io.WriteString(o.Output, s)
			}
			return []byte(s), err
		}
		return nil, fmt.Errorf("%w: %s", ErrUnavailable, id)
	}
	if o.Stdout != nil {
		io.WriteString(o.Stdout, out)
		return nil, nil
	}
	if o.Output != nil {
		io.WriteString(o.Output, out)
	}
	return []byte(out), nil
}

// Index is the position of the first call with this exact key (-1: none).
func (f *FakeRunner) Index(key string) int {
	f.mu.Lock()
	defer f.mu.Unlock()
	for i, c := range f.Calls {
		if c == key {
			return i
		}
	}
	return -1
}

// Called reports whether a call with this exact key was made.
func (f *FakeRunner) Called(key string) bool {
	f.mu.Lock()
	defer f.mu.Unlock()
	for _, c := range f.Calls {
		if c == key {
			return true
		}
	}
	return false
}

// ExitCode reports whether err is the command exiting with status code
// (also through systemd-run --wait, which passes the status on).
func ExitCode(err error, code int) bool {
	var ee *exec.ExitError
	return errors.As(err, &ee) && ee.ExitCode() == code
}

// chromeFlags are the only browser options NimVor passes (exact, or "name=" prefixes whose values are checked).
var chromeFlags = map[string]bool{
	"--headless=new": true, "--disable-gpu": true, "--hide-scrollbars": true, "--no-first-run": true, "--no-default-browser-check": true,
	"--disable-extensions": true, "--disable-dev-shm-usage": true, "--mute-audio": true, "--ignore-certificate-errors": true,
	"--no-sandbox": true, "--disable-crash-reporter": true, "--disable-background-networking": true,
	// The page is opened exactly as asked: a website without HTTPS must not be upgraded to it.
	"--disable-features=HttpsUpgrades,HttpsFirstBalancedModeAutoEnable": true,
}

var (
	chromeSizeRe   = regexp.MustCompile(`^--window-size=[0-9]{3,4},[0-9]{3,4}$`)
	chromeBudgetRe = regexp.MustCompile(`^--virtual-time-budget=[0-9]{3,5}$`)
	chromePathRe   = regexp.MustCompile(`^--(screenshot|user-data-dir)=/run/nimvor-run/shot-[a-f0-9]{16}(/[A-Za-z0-9._-]+)?$`)
	chromeHostRe   = regexp.MustCompile(`^--host-resolver-rules=MAP ([a-z0-9][a-z0-9.-]{0,251}[a-z0-9]) ([0-9]{1,3}(?:\.[0-9]{1,3}){3})$`)
	chromeURLRe    = regexp.MustCompile(`^https?://([a-z0-9][a-z0-9.-]{0,251}[a-z0-9])/$`)
)

// interfaceAddrs lists this server's addresses (replaced in tests).
var interfaceAddrs = net.InterfaceAddrs

// thisServerIPv4 reports whether s is the loopback address or an address
// of one of this server's own interfaces: the browser may be pointed at the
// server itself (a website with its own address is served only there), never
// at another machine.
func thisServerIPv4(s string) bool {
	ip := net.ParseIP(s)
	if ip == nil || ip.To4() == nil {
		return false
	}
	if ip.IsLoopback() {
		return true
	}
	addrs, err := interfaceAddrs()
	if err != nil {
		return false
	}
	for _, a := range addrs {
		if n, ok := a.(*net.IPNet); ok && n.IP.Equal(ip) {
			return true
		}
	}
	return false
}

// chromeAllowed accepts only the browser command line NimVor builds to photograph a website's home page: fixed
// flags, a screenshot file and profile folder in a private /tmp name, the one host mapped to this server (loopback or one of its own addresses), and
// that host's address as the single page to open.
func chromeAllowed(args []string) bool {
	mapped, page := "", ""
	for _, a := range args {
		switch {
		case chromeFlags[a], chromeSizeRe.MatchString(a), chromeBudgetRe.MatchString(a), chromePathRe.MatchString(a):
		case chromeHostRe.MatchString(a):
			m := chromeHostRe.FindStringSubmatch(a)
			if !thisServerIPv4(m[2]) {
				return false
			}
			mapped = m[1]
		case chromeURLRe.MatchString(a):
			if page != "" {
				return false
			}
			page = chromeURLRe.FindStringSubmatch(a)[1]
		default:
			return false
		}
	}
	return page != "" && page == mapped
}
