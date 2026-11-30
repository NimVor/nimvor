package files

import (
	"context"
	"regexp"
	"strconv"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/validate"
)

// PHP syntax check. The code goes to `php -l` on standard input, so no path from the browser reaches a command line and
// the file on disk is not needed (an unsaved buffer can be checked). `php -l` only parses; it never runs the code.
// It runs as the website's own account (never root) in that account's resource slice, with the version's CLI binary
// (php8.3, the same minor version as the website's PHP-FPM pool), no php.ini (-n: nothing but the parser) and a
// timeout.
type LintIssue struct {
	Severity string `json:"severity"` // error, warning or deprecated
	Message  string `json:"message"`
	Line     int    `json:"line"`
}

// LintResult is what the syntax check found.
type LintResult struct {
	OK      bool        `json:"ok"`
	Version string      `json:"php_version"` // the version of the binary that checked
	Binary  string      `json:"binary"`      // its name, e.g. php8.3
	Issues  []LintIssue `json:"issues"`
}

var (
	lintLine  = regexp.MustCompile(`^(?:PHP )?(Parse error|Fatal error|Warning|Deprecated|Notice): (.*) in (?:Standard input code|.*) on line ([0-9]+)$`)
	phpBanner = regexp.MustCompile(`^PHP ([0-9]+\.[0-9]+\.[0-9]+[^ ]*)`)
)

const maxLintBytes = 2 << 20

// ParseLint reads the output of php -l.
func ParseLint(out string) []LintIssue {
	issues := []LintIssue{}
	seen := map[string]bool{}
	for _, l := range strings.Split(out, "\n") {
		m := lintLine.FindStringSubmatch(strings.TrimSpace(l))
		if m == nil {
			continue
		}
		n, _ := strconv.Atoi(m[3])
		key := m[1] + "|" + strings.TrimSpace(m[2]) + "|" + m[3] // php prints the same error on stderr and stdout
		if seen[key] {
			continue
		}
		seen[key] = true
		sev := "error"
		switch m[1] {
		case "Warning", "Notice":
			sev = "warning"
		case "Deprecated":
			sev = "deprecated"
		}
		issues = append(issues, LintIssue{Severity: sev, Message: strings.TrimSpace(m[2]), Line: n})
	}
	return issues
}

// Lint checks PHP source with the CLI of the given version, as the website's account.
func Lint(ctx context.Context, env *host.Env, s *Site, version, content string) (*LintResult, error) {
	if err := validate.PHPVersion("php_version", version); err != nil {
		return nil, host.Invalid(err)
	}
	if len(content) > maxLintBytes {
		return nil, actions.InvalidParams("content: too large to check")
	}
	bin := "php" + version
	if !env.Runner.Available(bin) {
		return nil, actions.Conflict("PHP " + version + " is not installed, so the syntax cannot be checked with it.")
	}
	accounts, err := env.Accounts()
	if err != nil {
		return nil, actions.Failed("The website's account could not be looked up.", "")
	}
	var cred *execx.Credential
	for _, u := range accounts {
		if u.UID == s.uid {
			if cred, _, err = env.Credential(u.Name); err != nil {
				return nil, actions.Conflict("The syntax check only runs as the website's own account, and it cannot here: " + err.Error())
			}
			break
		}
	}
	if cred == nil {
		return nil, actions.Conflict("The website's files belong to an account that cannot run commands, so the syntax cannot be checked.")
	}
	res := &LintResult{Binary: bin, Issues: []LintIssue{}}
	if out, err := env.Runner.RunWith(ctx, bin, execx.Opts{As: cred, Timeout: 5 * time.Second}, "-n", "-v"); err == nil {
		if m := phpBanner.FindStringSubmatch(strings.SplitN(string(out), "\n", 2)[0]); m != nil {
			res.Version = m[1]
		}
	}
	out, err := env.Runner.RunWith(ctx, bin, execx.Opts{
		As: cred, Timeout: 10 * time.Second, Stdin: strings.NewReader(content),
		Env: []string{"PHP_INI_SCAN_DIR="},
	}, "-n", "-d", "display_errors=1", "-d", "html_errors=0", "-d", "error_reporting=-1", "-d", "log_errors=0", "-l")
	res.Issues = ParseLint(string(out))
	// php -l exits 255 on a syntax error; that is a result, not a failure of the check.
	res.OK = err == nil && len(res.Issues) == 0
	if err != nil && len(res.Issues) == 0 {
		res.Issues = append(res.Issues, LintIssue{Severity: "error", Message: "The syntax check did not complete: " + strings.TrimSpace(string(out))})
	}
	return res, nil
}
