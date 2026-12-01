package dbtools

import (
	"context"
	"strings"
	"sync"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/phpmgr"
)

// PostgreSQL in Adminer. Adminer is one PHP file that speaks to several database servers; which ones depends on the
// PHP extensions of the PHP version its pool runs in. For PostgreSQL that is "pgsql", which NimVor's PHP manager
// already installs and enables per PHP version ("PostgreSQL (pgsql, PDO)"), so nothing is installed here: the status
// says whether the extension is there, and the sign-in is refused, with what to do, when it is not.
//
// phpMyAdmin is MySQL and MariaDB only and never offered for PostgreSQL. Only the PostgreSQL server NimVor manages on
// this machine is opened: the tools' entry page fixes the server to this machine, and a registered remote server is
// not reachable from them.

// pgsqlCache remembers the answer of "php -m" for a short time: the status is asked for on every database page.
var (
	pgsqlMu    sync.Mutex
	pgsqlCache = map[string]pgsqlAnswer{}
)

type pgsqlAnswer struct {
	loaded bool
	at     time.Time
}

const pgsqlCacheTTL = 30 * time.Second

// pgsqlLoaded reports whether PHP version v has the PostgreSQL extension loaded.
func (e env) pgsqlLoaded(ctx context.Context, v string) (bool, error) {
	pgsqlMu.Lock()
	if a, ok := pgsqlCache[v]; ok && e.Now().Sub(a.at) < pgsqlCacheTTL && !a.at.IsZero() {
		pgsqlMu.Unlock()
		return a.loaded, nil
	}
	pgsqlMu.Unlock()
	out, err := e.Runner.Run(ctx, "php"+v, "-m")
	if err != nil {
		return false, err
	}
	loaded := false
	for _, m := range phpmgr.ParseModules(string(out)) {
		if strings.EqualFold(m, "pgsql") {
			loaded = true
		}
	}
	pgsqlMu.Lock()
	pgsqlCache[v] = pgsqlAnswer{loaded: loaded, at: e.Now()}
	pgsqlMu.Unlock()
	return loaded, nil
}

// forgetPgsql drops what is remembered about a PHP version (after the extension was switched on or off).
func forgetPgsql(v string) {
	pgsqlMu.Lock()
	delete(pgsqlCache, v)
	pgsqlMu.Unlock()
}

// postgresHint is what to do when Adminer's PHP cannot speak to PostgreSQL.
func postgresHint(v string) string {
	return "Adminer runs in PHP " + v + ", which has no PostgreSQL extension. Turn on \"PostgreSQL (pgsql, PDO)\" for PHP " + v +
		" in the PHP manager (PHP, then " + v + ", then Extensions), then open the database again."
}

// postgresReady is nil when an Adminer sign-in to a PostgreSQL database can work: the extension is there.
func (e env) postgresReady(ctx context.Context, st State) error {
	if st.PHP == "" {
		return actions.Conflict("Adminer is not set up yet. Install it again from the Database tools page.")
	}
	ok, err := e.pgsqlLoaded(ctx, st.PHP)
	if err != nil {
		return actions.Failed("PHP "+st.PHP+" could not be checked for its PostgreSQL extension.", err.Error())
	}
	if !ok {
		return actions.Conflict(postgresHint(st.PHP))
	}
	return nil
}

// withPostgres adds to an installed Adminer's status entry what the page needs to offer PostgreSQL: whether it can be
// opened and, when it cannot, why. Other tools and an Adminer that is not installed are left alone.
func (e env) withPostgres(ctx context.Context, status map[string]any) map[string]any {
	st := e.load()
	list, _ := status["tools"].([]map[string]any)
	for _, t := range list {
		if t["id"] != "adminer" || t["installed"] != true {
			continue
		}
		info := map[string]any{"supported": false, "php": st.PHP}
		if err := e.postgresReady(ctx, st); err != nil {
			info["hint"] = postgresHint(st.PHP)
			if st.PHP == "" {
				info["hint"] = "Adminer is not set up yet."
			}
		} else {
			info["supported"] = true
		}
		t["postgres"] = info
	}
	return status
}
