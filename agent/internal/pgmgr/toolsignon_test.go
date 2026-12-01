package pgmgr

import (
	"context"
	"os/exec"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

// asPostgres runs SQL through the postgres account's own socket access (the test cluster trusts it).
func (c *cluster) asPostgres(t *testing.T, sql string) {
	t.Helper()
	cmd := exec.Command("runuser", "-u", "postgres", "--", "psql", "-X", "-q", "-v", "ON_ERROR_STOP=1", "-h", c.dir, "-p", strconv.Itoa(c.port), "-d", "postgres", "-c", sql)
	cmd.Dir = "/"
	if out, err := cmd.CombinedOutput(); err != nil {
		t.Fatalf("%s: %v\n%s", sql, err, out)
	}
}

func TestToolAccountNames(t *testing.T) {
	a, b := ToolAccountName("shop"), ToolAccountName("blog")
	if a == b || !IsToolAccount(a) || !IsToolAccount(b) || a != ToolAccountName("shop") {
		t.Errorf("names must be stable, distinct and recognisable: %s %s", a, b)
	}
	for _, bad := range []string{"", "nimvor_admin", "nimvor_t_", "nimvor_t_zzzzzzzzzzzzzzzz", "nimvor_t_0123456789abcdef0", "cust_a", "postgres"} {
		if IsToolAccount(bad) {
			t.Errorf("%q must not be a tool account", bad)
		}
	}
	// Customers cannot create such a role: "nimvor_" is reserved.
	if ValidName("user", a) == nil {
		t.Error("a user may create a role named like a tool account")
	}
}

// The database side of the one-click sign-in, against a real server with NimVor's own (non-superuser) provisioning role.
func TestToolSignonIsolatesTheRoleToOneDatabase(t *testing.T) {
	c := startCluster(t)
	h := testhost.New(t)
	c.admin(t, h.Env)
	h.Env.Now = time.Now // the server's VALID UNTIL is judged by the server's own clock, not the test host's fixed one
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	ctx := context.Background()

	mustCall(t, r, "pg.role_create", map[string]any{"name": "cust_a", "password": pwA})
	mustCall(t, r, "pg.role_create", map[string]any{"name": "cust_b", "password": pwB})
	mustCall(t, r, "pg.database_create", map[string]any{"name": "db_a", "owner": "cust_a"})
	mustCall(t, r, "pg.database_create", map[string]any{"name": "db_a2", "owner": "cust_a"}) // same owner, another database
	mustCall(t, r, "pg.database_create", map[string]any{"name": "db_b", "owner": "cust_b"})

	user, pw, err := ToolSignon(ctx, h.Env, "db_a", 2*time.Hour)
	if err != nil {
		t.Fatal(err)
	}
	if user != ToolAccountName("db_a") || len(pw) < 24 {
		t.Fatalf("%s %d", user, len(pw))
	}

	// In db_a it works as the owner: what it creates belongs to the owner, not to the sign-in role.
	s, err := c.as(user, pw, "db_a")
	if err != nil {
		t.Fatalf("the sign-in role cannot enter its database: %v / %+v", err, err)
	}
	var cur, sess string
	if err := s.QueryRow(ctx, `SELECT current_user, session_user`).Scan(&cur, &sess); err != nil || cur != "cust_a" || sess != user {
		t.Fatalf("acts as %q (session %q), want the owner: %v", cur, sess, err)
	}
	if _, err := s.Exec(ctx, `CREATE TABLE made_in_adminer (id int)`); err != nil {
		t.Fatalf("cannot create a table: %v", err)
	}
	var owner string
	if err := s.QueryRow(ctx, `SELECT tableowner FROM pg_tables WHERE tablename = 'made_in_adminer'`).Scan(&owner); err != nil || owner != "cust_a" {
		t.Errorf("the table belongs to %q, want cust_a: %v", owner, err)
	}
	// ... and is the customer's own as well.
	own, err := c.as("cust_a", pwA, "db_a")
	if err != nil {
		t.Fatal(err)
	}
	if _, err := own.Exec(ctx, `INSERT INTO made_in_adminer VALUES (1)`); err != nil {
		t.Errorf("the owner cannot use what the tool created: %v", err)
	}
	own.Close(ctx)

	// It cannot become anyone else, create roles, run programs or read server files.
	for _, stmt := range []string{`SET ROLE cust_b`, `SET ROLE nimvor_admin`, `SET ROLE postgres`, `CREATE ROLE evil LOGIN`, `COPY made_in_adminer FROM PROGRAM 'id'`, `SELECT pg_read_file('/etc/passwd')`, `ALTER ROLE ` + user + ` SUPERUSER`} {
		if _, err := s.Exec(ctx, stmt); err == nil {
			t.Errorf("the sign-in session was allowed: %s", stmt)
		}
	}
	s.Close(ctx)

	// It reaches no other database: not another one of the same owner, not another customer's, not the maintenance ones.
	for _, db := range []string{"db_a2", "db_b", "postgres", "template1"} {
		if x, err := c.as(user, pw, db); err == nil {
			x.Close(ctx)
			t.Errorf("the sign-in role for db_a entered %s", db)
		}
	}

	// It is not listed among the users who may connect, and customers' role lists do not show it.
	out := mustCall(t, r, "pg.grant_list", map[string]any{"database": "db_a"})
	if strings.Contains(strings.Join(grantNames(out), ","), "nimvor_t_") {
		t.Errorf("the tool role is listed as a user with access: %v", out)
	}

	// A new sign-in changes the password: the old one no longer works.
	_, pw2, err := ToolSignon(ctx, h.Env, "db_a", 2*time.Hour)
	if err != nil || pw2 == pw {
		t.Fatalf("second sign-in: %v", err)
	}
	if x, err := c.as(user, pw, "db_a"); err == nil {
		x.Close(ctx)
		t.Error("the previous password still works")
	}
	live, err := c.as(user, pw2, "db_a")
	if err != nil {
		t.Fatal(err)
	}

	// Locking ends the sessions that are open and refuses new ones.
	if err := LockToolAccount(ctx, h.Env, user); err != nil {
		t.Fatal(err)
	}
	if _, err := live.Exec(ctx, `SELECT 1`); err == nil {
		t.Error("a session that was open before the lock survived it")
	}
	if x, err := c.as(user, pw2, "db_a"); err == nil {
		x.Close(ctx)
		t.Error("a locked role can still sign in")
	}
	if err := LockToolAccount(ctx, h.Env, user); err != nil {
		t.Errorf("locking twice must be harmless: %v", err)
	}
	if err := LockToolAccount(ctx, h.Env, "nimvor_t_0123456789abcdef"); err != nil {
		t.Errorf("locking a role that is gone must be harmless: %v", err)
	}
	if err := LockToolAccount(ctx, h.Env, "cust_a"); err == nil {
		t.Error("LockToolAccount accepted a customer's role")
	}

	// A sign-in whose time has already passed cannot be used: the server's own VALID UNTIL, should the lock never run.
	user3, pw3, err := ToolSignon(ctx, h.Env, "db_b", -time.Minute)
	if err != nil {
		t.Fatal(err)
	}
	if x, err := c.as(user3, pw3, "db_b"); err == nil {
		x.Close(ctx)
		t.Error("an expired sign-in role could log in")
	}
}

func TestToolSignonRefusesWhatMustNotBeBorrowed(t *testing.T) {
	c := startCluster(t)
	h := testhost.New(t)
	c.admin(t, h.Env)
	ctx := context.Background()

	for _, stmt := range []string{`CREATE ROLE rich LOGIN CREATEDB`, `CREATE ROLE srv LOGIN`, `GRANT pg_read_server_files TO srv`, `CREATE ROLE boss LOGIN SUPERUSER`,
		`CREATE DATABASE su_db`, `CREATE DATABASE createdb_db OWNER rich`, `CREATE DATABASE srv_db OWNER srv`, `CREATE DATABASE boss_db OWNER boss`} {
		c.asPostgres(t, stmt)
	}
	for _, db := range []string{"postgres", "template1", "template0", "su_db", "createdb_db", "srv_db", "boss_db"} {
		if _, _, err := ToolSignon(ctx, h.Env, db, time.Hour); err == nil {
			t.Errorf("a sign-in role was prepared for %s", db)
		} else if _, ok := err.(*actions.Error); !ok {
			t.Errorf("%s: want a friendly error, got %T %v", db, err, err)
		}
	}
	if _, _, err := ToolSignon(ctx, h.Env, "nope", time.Hour); err == nil || !strings.Contains(err.Error(), "does not exist") {
		t.Errorf("an unknown database: %v", err)
	}
	// Nothing was created for the refused ones.
	var n int
	s, err := c.as("nimvor_admin", "admin-secret-for-tests", "postgres")
	if err != nil {
		t.Fatal(err)
	}
	defer s.Close(ctx)
	if err := s.QueryRow(ctx, `SELECT count(*) FROM pg_roles WHERE rolname LIKE 'nimvor\_t\_%'`).Scan(&n); err != nil || n != 0 {
		t.Errorf("%d sign-in roles exist after only refusals: %v", n, err)
	}
}

func grantNames(v any) []string {
	switch m := v.(type) {
	case map[string]any:
		if us, ok := m["users"].([]string); ok {
			return us
		}
	}
	return nil
}
