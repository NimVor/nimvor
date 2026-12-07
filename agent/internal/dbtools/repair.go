package dbtools

import (
	"context"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/agentfs"
)

// repairSnippet rewrites the Nginx snippet of an installation made before the raw Adminer file was refused (its text lacks the rule), so a
// server that already has Adminer is protected after the agent is updated, not only after Adminer is installed again. The change is
// tested with nginx -t and rolled back when refused; it only happens once, because afterwards the text has the rule.
func (e env) repairSnippet(ctx context.Context) {
	defer e.LockWebConfig()()
	mu.Lock()
	defer mu.Unlock()
	st := e.load()
	ids := e.installedIDs(st)
	adminer := false
	for _, id := range ids {
		adminer = adminer || id == "adminer"
	}
	if !adminer {
		return
	}
	cur, err := e.Root.ReadFile(e.snippetFile())
	if err != nil || strings.Contains(string(cur), rawAdminer) {
		return
	}
	set := e.Changes("dbtools")
	set.Write(e.snippetFile(), []byte(e.renderSnippet(ids)), 0o644, agentfs.RootOwner)
	if _, err := set.Commit(func() error { return e.NginxTest(ctx) }); err != nil {
		e.Log.Warn("the Adminer rule could not be added to the Nginx snippet", "error", err)
		return
	}
	// Whichever web server serves now reads its own copy (Apache is rendered again from the saved state).
	if err := e.ReloadNginx(ctx); err != nil {
		e.Log.Warn("the web server did not reload after the Adminer rule was added", "error", err)
	}
}
