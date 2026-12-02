package host_test

import (
	"context"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func TestAChangeToANginxFileAlsoRefreshesTheLiveApacheWhileApacheIsTheWebServer(t *testing.T) {
	h := testhost.New(t)
	n := 0
	old := host.LiveRefresh
	host.LiveRefresh = func(context.Context, *host.Env) error { n++; return nil }
	defer func() { host.LiveRefresh = old }()
	ctx := context.Background()
	if err := h.Env.ReloadNginx(ctx); err != nil || n != 0 {
		t.Errorf("with Nginx active nothing is refreshed: %v %d", err, n)
	}
	h.Env.Web = &apacheLike{}
	if err := h.Env.ReloadNginx(ctx); err != nil || n != 1 {
		t.Errorf("with Apache active the live instance is refreshed: %v %d", err, n)
	}
}

func TestARefreshThatFailsIsAnErrorTheWriterUndoesItsChangeFor(t *testing.T) {
	h := testhost.New(t)
	old := host.LiveRefresh
	host.LiveRefresh = func(context.Context, *host.Env) error { return context.DeadlineExceeded }
	defer func() { host.LiveRefresh = old }()
	h.Env.Web = &apacheLike{}
	if err := h.Env.ReloadNginx(context.Background()); err == nil {
		t.Error("the writer must hear that Apache did not accept the change")
	}
}

type apacheLike struct{ fakeEngine }

func (*apacheLike) ID() string { return "apache" }
