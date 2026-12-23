package sites

import (
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func TestMailCaptureSendsPHPMailToTheLocalInboxOnly(t *testing.T) {
	old := execx.SendmailShim
	execx.SendmailShim = "/usr/local/bin/nimvor-agent"
	defer func() { execx.SendmailShim = old }()
	h := testhost.New(t)
	m := &Manager{Env: h.Env}
	normal := m.layout(Spec{Domain: "shop.test", User: "u", Root: "/home/u"})
	if normal.Sendmail != "/usr/local/bin/nimvor-agent sendmail -t -i" {
		t.Fatalf("normal: %q", normal.Sendmail)
	}
	cap := m.layout(Spec{Domain: "shop.test", User: "u", Root: "/home/u", MailCapture: true})
	if !strings.Contains(cap.Sendmail, "sendmail --smtp 127.0.0.1:1025 -t -i") {
		t.Fatalf("capture: %q", cap.Sendmail)
	}
}
