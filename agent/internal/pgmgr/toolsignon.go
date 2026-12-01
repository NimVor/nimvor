package pgmgr

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"regexp"
	"time"

	"github.com/jackc/pgx/v5"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// Adminer signs in to a PostgreSQL database with a role of its own per database (nimvor_t_<hash>), never with the
// database owner's password and never with NimVor's provisioning role. The role:
//
//   - may log in only between a sign-in and its expiry: each sign-in gives it a fresh random password, a
//     VALID UNTIL and LOGIN; LockToolAccount (and the server's own VALID UNTIL, should that never run) ends it;
//   - may connect to that one database (CONNECT is granted on it alone, and every NimVor database refuses PUBLIC);
//   - acts as the database's owner inside that database only: it is a member of the owner that inherits nothing
//     (NOINHERIT / INHERIT FALSE, SET TRUE) and ALTER ROLE ... IN DATABASE ... SET role makes each session start as the
//     owner. What it creates is therefore owned by the owner, exactly as if the owner had created it, and it can
//     reach no other database, not even one of the same owner, because its own login role has no CONNECT there;
//   - has no superuser, createdb, createrole, replication or bypassrls rights, at most six connections.
//
// Only the local server is ever opened this way: a registered remote server is not reachable from the web tools.

// ToolPrefix marks the tools' sign-in roles; "nimvor_" names are reserved, so users cannot create such a role, and
// the role lists do not show them.
const ToolPrefix = "nimvor_t_"

var toolAccountRe = regexp.MustCompile(`^` + ToolPrefix + `[0-9a-f]{16}$`)

// ToolAccountName returns the sign-in role of a database. The hash keeps it unique and short whatever the name.
func ToolAccountName(db string) string {
	sum := sha256.Sum256([]byte("pgtool:" + db))
	return ToolPrefix + hex.EncodeToString(sum[:8])
}

// IsToolAccount reports whether name is a tools' sign-in role.
func IsToolAccount(name string) bool { return toolAccountRe.MatchString(name) }

// toolOwner reads the owner of db and refuses what must never be opened with a borrowed identity: a system or
// maintenance database, and an owner that is a superuser, holds an administrative attribute, belongs to one of
// PostgreSQL's server-access roles (pg_read_server_files, pg_execute_server_program ...) or is a NimVor role.
func (s *session) toolOwner(ctx context.Context, db string) (string, error) {
	var owner string
	var super, createrole, createdb, repl, bypass, template bool
	err := s.QueryRow(ctx, `
		SELECT r.rolname, r.rolsuper, r.rolcreaterole, r.rolcreatedb, r.rolreplication, r.rolbypassrls, d.datistemplate
		FROM pg_database d JOIN pg_roles r ON r.oid = d.datdba WHERE d.datname = $1`, db).
		Scan(&owner, &super, &createrole, &createdb, &repl, &bypass, &template)
	if err == pgx.ErrNoRows {
		return "", actions.NotFound("database " + db + " does not exist")
	}
	if err != nil {
		return "", actions.Failed("The database server did not answer.", friendly(err))
	}
	if template || db == "postgres" || db == "template0" || db == "template1" {
		return "", actions.Conflict("The maintenance databases cannot be opened in a database tool.")
	}
	if super || createrole || createdb || repl || bypass || isSystemRole(owner) {
		return "", actions.Conflict("The owner of " + db + " has administrative rights, so a database tool will not open it. Use the built-in browser.")
	}
	var privileged bool
	if err := s.QueryRow(ctx, `
		SELECT EXISTS (SELECT 1 FROM pg_roles g WHERE g.rolname LIKE 'pg\_%' AND g.rolname <> 'pg_database_owner'
		                 AND pg_has_role($1::text, g.oid, 'MEMBER'))`, owner).Scan(&privileged); err != nil {
		return "", actions.Failed("The database server did not answer.", friendly(err))
	}
	if privileged {
		return "", actions.Conflict("The owner of " + db + " belongs to a PostgreSQL server role, so a database tool will not open it. Use the built-in browser.")
	}
	return owner, nil
}

// ToolSignon prepares the sign-in role for db on the local server and returns its name and a new password. The
// role works until validFor has passed.
func ToolSignon(ctx context.Context, env *host.Env, db string, validFor time.Duration) (user, password string, err error) {
	if db == "" || len(db) > 63 {
		return "", "", actions.InvalidParams("database: a database name is required.")
	}
	pw, err := randomPassword()
	if err != nil {
		return "", "", err
	}
	user = ToolAccountName(db)
	until := env.Now().UTC().Add(validFor).Format("2006-01-02 15:04:05+00")
	err = withSession(ctx, env, nil, "postgres", func(s *session) error {
		owner, err := s.toolOwner(ctx, db)
		if err != nil {
			return err
		}
		exists, err := s.roleExists(ctx, user)
		if err != nil {
			return err
		}
		// The privilege attributes are fixed when the role is created: a provisioning role that is not a superuser may
		// not even restate them in ALTER ROLE, so an existing role only gets a new password and a new expiry.
		stmt := "CREATE ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS NOINHERIT CONNECTION LIMIT 6 PASSWORD %L VALID UNTIL %L"
		if exists {
			stmt = "ALTER ROLE %I LOGIN NOINHERIT CONNECTION LIMIT 6 PASSWORD %L VALID UNTIL %L"
		}
		if err := s.execf(ctx, stmt, user, pw, until); err != nil {
			return actions.Failed("The sign-in role could not be prepared.", friendly(err))
		}
		// May become the owner, inherits nothing from it.
		grant := "GRANT %I TO %I"
		if s.version >= 160000 {
			grant += " WITH INHERIT FALSE, SET TRUE"
		}
		if err := s.execf(ctx, grant, owner, user); err != nil {
			return actions.Failed("The sign-in role could not be given the database owner's identity.", friendly(err))
		}
		// CONNECT is granted by the database's owner, which a provisioning role that is not a superuser acts as.
		if !s.super {
			if err := s.execf(ctx, "SET ROLE %I", owner); err != nil {
				return actions.Failed("The provisioning account cannot act for the database owner.", friendly(err))
			}
			defer func() { _, _ = s.Exec(ctx, "RESET ROLE") }()
		}
		if err := s.execf(ctx, "GRANT CONNECT ON DATABASE %I TO %I", db, user); err != nil {
			return actions.Failed("The sign-in role could not be allowed to connect.", friendly(err))
		}
		if !s.super {
			_, _ = s.Exec(ctx, "RESET ROLE")
		}
		if err := s.execf(ctx, "ALTER ROLE %I IN DATABASE %I SET role = %L", user, db, owner); err != nil {
			return actions.Failed("The sign-in role could not be set to start as the database owner.", friendly(err))
		}
		return nil
	})
	if err != nil {
		return "", "", err
	}
	return user, pw, nil
}

// LockToolAccount ends a sign-in role: no login, a password nobody knows, and its open sessions are closed.
func LockToolAccount(ctx context.Context, env *host.Env, user string) error {
	if !IsToolAccount(user) {
		return host.Invalid(fmt.Errorf("%q is not a database tools account", user))
	}
	pw, err := randomPassword()
	if err != nil {
		return err
	}
	return withSession(ctx, env, nil, "postgres", func(s *session) error {
		ok, err := s.roleExists(ctx, user)
		if err != nil {
			return err
		}
		if !ok {
			return nil // nothing to lock: the role is gone
		}
		if err := s.execf(ctx, "ALTER ROLE %I NOLOGIN PASSWORD %L VALID UNTIL '-infinity'", user, pw); err != nil {
			return actions.Failed("The sign-in role could not be locked.", friendly(err))
		}
		// A session that is still open would outlive the lock. Not being allowed to end it is not a reason to
		// leave the role unlocked, so it is reported separately.
		if _, err := s.Exec(ctx, `SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE usename = $1`, user); err != nil {
			return actions.Failed("The sign-in role was locked, but its open sessions could not be closed.", friendly(err))
		}
		return nil
	})
}
