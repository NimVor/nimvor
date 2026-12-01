package dbtools

import (
	"context"
	"encoding/json"
	"errors"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strings"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

type pgFake struct {
	signons []string
	locks   []string
	lockErr error
}

// pgSetup installs phpMyAdmin and Adminer on a test host whose PHP does (or does not) have the PostgreSQL extension, and
// stands in for the PostgreSQL server.
func pgSetup(t *testing.T, withPgsql bool) (*testhost.Host, env, *actions.Registry, *pgFake) {
	t.Helper()
	h, e := setup(t)
	mods := "[PHP Modules]\nmysqli\nmbstring\ndom\nxml\nsession\njson\nctype\ncurl\n"
	if withPgsql {
		mods += "pgsql\npdo_pgsql\n"
	}
	h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "php8.3" && len(args) == 1 && args[0] == "-m" {
			return mods, nil, true
		}
		if id == "mysql" && len(args) > 0 && args[len(args)-1] != "--help" {
			return "1\n", nil, true
		}
		return "", nil, false
	}
	serveTools(t)
	old := probe
	probe = func(context.Context, string) error { return nil }
	t.Cleanup(func() { probe = old })
	for _, id := range []string{"phpmyadmin", "adminer"} {
		tool, _ := toolByID(id)
		if _, err := e.install(context.Background(), tool, io.Discard); err != nil {
			t.Fatal(err)
		}
	}
	f := &pgFake{}
	oldSign, oldLock := pgSignon, pgLock
	pgSignon = func(_ context.Context, _ *host.Env, db string, validFor time.Duration) (string, string, error) {
		f.signons = append(f.signons, db+"/"+validFor.String())
		return "nimvor_t_0123456789abcdef", "pw-" + strings.Repeat("x", 30), nil
	}
	pgLock = func(_ context.Context, _ *host.Env, user string) error {
		f.locks = append(f.locks, user)
		return f.lockErr
	}
	pgsqlMu.Lock()
	pgsqlCache = map[string]pgsqlAnswer{}
	pgsqlMu.Unlock()
	t.Cleanup(func() { pgSignon, pgLock = oldSign, oldLock })
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	return h, e, r, f
}

func tokenOf(t *testing.T, h *testhost.Host, path string) map[string]any {
	t.Helper()
	m := regexp.MustCompile(`t=([a-f0-9]{32})$`).FindStringSubmatch(path)
	if m == nil {
		t.Fatalf("path = %q", path)
	}
	var tok map[string]any
	if err := json.Unmarshal([]byte(h.Read("var/lib/nimvor-dbtools/tmp/signon/"+m[1]+".json")), &tok); err != nil {
		t.Fatal(err)
	}
	return tok
}

func TestPostgresSignonOpensAdminerWithThePgsqlDriver(t *testing.T) {
	h, e, r, f := pgSetup(t, true)
	res, err := callAction(t, r, "dbtools.signon", map[string]any{"tool": "adminer", "database": "shop_pg", "engine": "postgres"})
	if err != nil {
		t.Fatal(err)
	}
	if !regexp.MustCompile(`^/dbtools/adminer/nimvor-signon\.php\?t=[a-f0-9]{32}$`).MatchString(res["path"].(string)) {
		t.Fatalf("path = %v", res["path"])
	}
	tok := tokenOf(t, h, res["path"].(string))
	if tok["driver"] != "pgsql" || tok["db"] != "shop_pg" || tok["user"] != "nimvor_t_0123456789abcdef" {
		t.Errorf("token = %v", tok)
	}
	if len(f.signons) != 1 || f.signons[0] != "shop_pg/2h0m0s" {
		t.Errorf("the PostgreSQL side was asked: %v", f.signons)
	}
	ss := e.loadSignon()
	if _, ok := ss.PG["nimvor_t_0123456789abcdef"]; !ok || len(ss.Accounts) != 0 {
		t.Errorf("state = %+v: the role belongs in the PostgreSQL list, not the MySQL one", ss)
	}
	// MySQL stays as it was: no driver in the token, the MySQL account list, nothing asked of PostgreSQL.
	res, err = callAction(t, r, "dbtools.signon", map[string]any{"tool": "adminer", "database": "shop"})
	if err != nil {
		t.Fatal(err)
	}
	if _, has := tokenOf(t, h, res["path"].(string))["driver"]; has {
		t.Error("a MySQL token carries a driver")
	}
	res, _ = callAction(t, r, "dbtools.signon", map[string]any{"tool": "phpmyadmin", "database": "shop", "engine": "mysql"})
	if _, has := tokenOf(t, h, res["path"].(string))["driver"]; has {
		t.Error("a MySQL token carries a driver")
	}
	if len(f.signons) != 1 {
		t.Errorf("MySQL sign-ins reached PostgreSQL: %v", f.signons)
	}
}

func TestPostgresSignonRefusals(t *testing.T) {
	_, _, r, f := pgSetup(t, true)
	for name, p := range map[string]map[string]any{
		"phpMyAdmin cannot open PostgreSQL": {"tool": "phpmyadmin", "database": "shop_pg", "engine": "postgres"},
		"an unknown engine":                 {"tool": "adminer", "database": "shop_pg", "engine": "sqlite"},
		"an unknown tool":                   {"tool": "evil", "database": "shop_pg", "engine": "postgres"},
	} {
		if _, err := callAction(t, r, "dbtools.signon", p); err == nil {
			t.Errorf("%s was accepted", name)
		}
	}
	if len(f.signons) != 0 {
		t.Errorf("a refused request reached PostgreSQL: %v", f.signons)
	}
	// A failure on the PostgreSQL side is passed on, and leaves no token and no account behind.
	pgSignon = func(context.Context, *host.Env, string, time.Duration) (string, string, error) {
		return "", "", actions.Conflict("The owner of shop_pg has administrative rights.")
	}
	_, err := callAction(t, r, "dbtools.signon", map[string]any{"tool": "adminer", "database": "shop_pg", "engine": "postgres"})
	if err == nil || !strings.Contains(err.Error(), "administrative rights") {
		t.Errorf("%v", err)
	}
}

func TestPostgresSignonNeedsThePgsqlExtensionAndSaysWhatToDo(t *testing.T) {
	h, e, r, f := pgSetup(t, false)
	_, err := callAction(t, r, "dbtools.signon", map[string]any{"tool": "adminer", "database": "shop_pg", "engine": "postgres"})
	if err == nil || !strings.Contains(err.Error(), "PostgreSQL (pgsql, PDO)") || !strings.Contains(err.Error(), "PHP 8.3") {
		t.Fatalf("the refusal must say which extension and which PHP version: %v", err)
	}
	if len(f.signons) != 0 || len(e.loadSignon().PG) != 0 {
		t.Error("a PostgreSQL role was prepared although Adminer cannot use it")
	}
	if entries, _ := os.ReadDir(filepath.Join(h.Base, "var/lib/nimvor-dbtools/tmp/signon")); len(entries) != 0 {
		t.Errorf("a token was written: %v", entries)
	}
	// MySQL is not affected by the missing extension.
	if _, err := callAction(t, r, "dbtools.signon", map[string]any{"tool": "adminer", "database": "shop"}); err != nil {
		t.Errorf("MySQL sign-in broke without the PostgreSQL extension: %v", err)
	}
}

func TestStatusReportsPostgresSupportOfAnInstalledAdminer(t *testing.T) {
	for _, with := range []bool{true, false} {
		_, _, r, _ := pgSetup(t, with)
		res, err := callAction(t, r, "dbtools.status", map[string]any{})
		if err != nil {
			t.Fatal(err)
		}
		found := 0
		for _, x := range res["tools"].([]any) {
			tl := x.(map[string]any)
			info, has := tl["postgres"].(map[string]any)
			if tl["id"] != "adminer" {
				if has {
					t.Errorf("%v must not claim PostgreSQL support", tl["id"])
				}
				continue
			}
			found++
			if !has || info["supported"] != with || info["php"] != "8.3" {
				t.Errorf("with=%v: %v", with, tl)
			}
			if hint, _ := info["hint"].(string); !with && !strings.Contains(hint, "PostgreSQL (pgsql, PDO)") || with && hint != "" {
				t.Errorf("with=%v hint=%q", with, info["hint"])
			}
		}
		if found != 1 {
			t.Errorf("adminer entries: %d", found)
		}
	}
}

func TestStatusOfAServerWithoutAdminerHasNoPostgresEntry(t *testing.T) {
	_, e := setup(t)
	s := e.withPostgres(context.Background(), e.status())
	for _, x := range s["tools"].([]map[string]any) {
		if _, has := x["postgres"]; has {
			t.Errorf("%v", x)
		}
	}
}

func TestSweepLocksPostgresRolesOnTheirOwnSchedule(t *testing.T) {
	h, e, r, f := pgSetup(t, true)
	if _, err := callAction(t, r, "dbtools.signon", map[string]any{"tool": "adminer", "database": "shop_pg", "engine": "postgres"}); err != nil {
		t.Fatal(err)
	}
	if res, err := callAction(t, r, "dbtools.signon_sweep", map[string]any{}); err != nil || res["pg_locked"] != nil || len(f.locks) != 0 {
		t.Fatalf("a role that is not due was locked: %v %v %v", res, err, f.locks)
	}
	h.Env.Now = func() time.Time { return time.Date(2026, 9, 1, 14, 30, 0, 0, time.UTC) } // past the two hours
	// The server is down: the role stays listed to be tried again.
	f.lockErr = errors.New("connection refused")
	res, err := callAction(t, r, "dbtools.signon_sweep", map[string]any{})
	if err != nil || res["pg_failed"] != float64(1) || len(e.loadSignon().PG) != 1 {
		t.Fatalf("%v %v %+v", res, err, e.loadSignon())
	}
	f.lockErr = nil
	res, err = callAction(t, r, "dbtools.signon_sweep", map[string]any{})
	if err != nil || res["pg_locked"] != float64(1) || len(e.loadSignon().PG) != 0 {
		t.Fatalf("%v %v %+v", res, err, e.loadSignon())
	}
	if got := strings.Join(f.locks, ","); got != "nimvor_t_0123456789abcdef,nimvor_t_0123456789abcdef" {
		t.Errorf("locks: %s", got)
	}
}

func TestSweepNeverTouchesPostgresWhenNoRoleWasPrepared(t *testing.T) {
	h, _, r, f := pgSetup(t, true)
	h.Env.Now = func() time.Time { return time.Date(2027, 1, 1, 0, 0, 0, 0, time.UTC) }
	res, err := callAction(t, r, "dbtools.signon_sweep", map[string]any{})
	if err != nil {
		t.Fatal(err)
	}
	if _, has := res["pg_locked"]; has || len(f.locks) != 0 {
		t.Errorf("%v %v", res, f.locks)
	}
}

// The sign-in page itself, run by PHP: the same page posts MySQL's driver for a MySQL token and PostgreSQL's for a
// PostgreSQL one, and a token cannot choose any other driver.
func TestAdminerSignonPagePostsTheDriverOfTheToken(t *testing.T) {
	php, err := exec.LookPath("php")
	if err != nil {
		t.Skip("php is not installed")
	}
	dir := t.TempDir()
	src := strings.ReplaceAll(signonPrelude+adminerSignon, Dir+"/tmp/signon/", dir+"/")
	page := filepath.Join(dir, "page.php")
	if err := os.WriteFile(page, []byte(src), 0o600); err != nil {
		t.Fatal(err)
	}
	render := func(claims map[string]any) string {
		t.Helper()
		tok := "0123456789abcdef0123456789abcdef"
		claims["exp"] = time.Now().Add(time.Minute).Unix()
		b, _ := json.Marshal(claims)
		if err := os.WriteFile(filepath.Join(dir, tok+".json"), b, 0o600); err != nil {
			t.Fatal(err)
		}
		cmd := exec.Command(php, "-d", "display_errors=1", page)
		cmd.Env = append(os.Environ(), "QUERY_STRING=t="+tok)
		cmd.Args = []string{php, "-d", "display_errors=1", "-r", `parse_str(getenv('QUERY_STRING'), $_GET); require $argv[1];`, page}
		out, err := cmd.CombinedOutput()
		if err != nil {
			t.Fatalf("php: %v\n%s", err, out)
		}
		return string(out)
	}
	base := map[string]any{"user": "u<\"x", "password": "p&w", "db": "d"}
	my := render(cloneMap(base))
	if !strings.Contains(my, `name="auth[driver]" value="server"`) || strings.Contains(my, "pgsql") {
		t.Errorf("a token without a driver must post MySQL's:\n%s", my)
	}
	pg := render(withDriver(base, "pgsql"))
	if !strings.Contains(pg, `name="auth[driver]" value="pgsql"`) || strings.Contains(pg, `value="server"`) {
		t.Errorf("a PostgreSQL token must post pgsql:\n%s", pg)
	}
	for _, bad := range []string{"mssql", "sqlite", "pgsql\"><x", "", "PGSQL"} {
		out := render(withDriver(base, bad))
		if !strings.Contains(out, `name="auth[driver]" value="server"`) {
			t.Errorf("driver %q was passed on:\n%s", bad, out)
		}
	}
	for _, want := range []string{`value="u&lt;&quot;x"`, `value="p&amp;w"`, `name="auth[server]" value="localhost"`} {
		if !strings.Contains(pg, want) {
			t.Errorf("the page lacks %s", want)
		}
	}
}

func cloneMap(m map[string]any) map[string]any {
	o := map[string]any{}
	for k, v := range m {
		o[k] = v
	}
	return o
}

func withDriver(m map[string]any, d string) map[string]any {
	o := cloneMap(m)
	o["driver"] = d
	return o
}
