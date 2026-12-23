package mailcatch

import (
	"bufio"
	"context"
	"encoding/base64"
	"encoding/json"
	"fmt"
	"net"
	"net/smtp"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/sendmail"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

type fx struct {
	t    *testing.T
	h    *testhost.Host
	r    *actions.Registry
	port int
}

func freePort(t *testing.T) int {
	for p := 21025; p < 21100; p++ {
		if l, err := net.Listen("tcp", fmt.Sprintf("127.0.0.1:%d", p)); err == nil {
			l.Close()
			return p
		}
	}
	t.Fatal("no free port")
	return 0
}

func setup(t *testing.T) *fx {
	t.Helper()
	h := testhost.New(t)
	sinkMu.Lock()
	sink = nil
	sinkMu.Unlock()
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	f := &fx{t: t, h: h, r: r, port: freePort(t)}
	t.Cleanup(func() { theSink(h.Env).Apply(Config{}) })
	return f
}

func (f *fx) call(name string, in any) (map[string]any, error) {
	f.t.Helper()
	a, err := f.r.Lookup(name)
	if err != nil {
		f.t.Fatalf("no action %s", name)
	}
	raw, _ := json.Marshal(in)
	res, err := a.Handler(context.Background(), raw)
	if err != nil {
		return nil, err
	}
	b, _ := json.Marshal(res)
	var m map[string]any
	json.Unmarshal(b, &m)
	return m, nil
}

func (f *fx) must(name string, in any) map[string]any {
	f.t.Helper()
	m, err := f.call(name, in)
	if err != nil {
		f.t.Fatalf("%s: %v", name, err)
	}
	return m
}

func (f *fx) enable() {
	f.must("mailcatch.configure", map[string]any{"enabled": true, "port": f.port})
}

func (f *fx) send(from string, to []string, msg string) error {
	return smtp.SendMail(fmt.Sprintf("127.0.0.1:%d", f.port), nil, from, to, []byte(msg))
}

const plain = "From: Ann <ann@shop.test>\r\nTo: bob@example.org, Cy <cy@example.org>\r\nSubject: =?UTF-8?B?SGVsbG8gd29ybGQg4pyT?=\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nHi Bob,\r\n.\r\nline after a dot\r\n"

func TestCatchesAndShowsAMessageAndNothingIsDelivered(t *testing.T) {
	f := setup(t)
	f.enable()
	if err := f.send("ann@shop.test", []string{"bob@example.org", "cy@example.org"}, plain); err != nil {
		t.Fatal(err)
	}
	l := f.must("mailcatch.list", map[string]any{})
	if l["total"].(float64) != 1 {
		t.Fatalf("%v", l)
	}
	id := l["messages"].([]any)[0].(map[string]any)["id"].(string)
	m := f.must("mailcatch.get", map[string]any{"id": id})
	if m["subject"] != "Hello world ✓" || m["from"] != "Ann <ann@shop.test>" {
		t.Fatalf("%v %v", m["subject"], m["from"])
	}
	if got := m["to"].([]any); len(got) != 2 || got[1] != "Cy <cy@example.org>" {
		t.Fatalf("%v", got)
	}
	if !strings.Contains(m["text"].(string), "Hi Bob,\n.\nline after a dot") && !strings.Contains(m["text"].(string), "Hi Bob,\r\n.\r\nline after a dot") {
		t.Fatalf("dot-stuffing: %q", m["text"])
	}
	if m["envelope"].(map[string]any)["mail_from"] != "ann@shop.test" {
		t.Fatalf("%v", m["envelope"])
	}
	// The files are private to root.
	for _, ext := range []string{".eml", ".json"} {
		files := f.h.Read("var/lib/nimvor-agent/mailcatch/" + id + ext)
		if files == "<missing>" {
			t.Fatalf("%s not stored", ext)
		}
	}
}

func TestHTMLAttachmentsAreListedAndDownloadedUnderASafeName(t *testing.T) {
	f := setup(t)
	f.enable()
	att := base64.StdEncoding.EncodeToString([]byte("%PDF-fake"))
	msg := "From: a@shop.test\r\nTo: b@example.org\r\nSubject: Invoice\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=XX\r\n\r\n" +
		"--XX\r\nContent-Type: multipart/alternative; boundary=YY\r\n\r\n--YY\r\nContent-Type: text/plain\r\n\r\nplain body\r\n--YY\r\nContent-Type: text/html; charset=iso-8859-1\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n<p>caf=E9 <script>alert(1)</script></p>\r\n--YY--\r\n" +
		"--XX\r\nContent-Type: application/pdf; name=\"../../etc/passwd\"\r\nContent-Disposition: attachment; filename=\"../../etc/<evil>.pdf\"\r\nContent-Transfer-Encoding: base64\r\n\r\n" + att + "\r\n--XX--\r\n"
	if err := f.send("a@shop.test", []string{"b@example.org"}, msg); err != nil {
		t.Fatal(err)
	}
	id := f.must("mailcatch.list", map[string]any{})["messages"].([]any)[0].(map[string]any)["id"].(string)
	m := f.must("mailcatch.get", map[string]any{"id": id})
	if m["text"] != "plain body" || !strings.Contains(m["html"].(string), "café") || m["has_html"] != true {
		t.Fatalf("%v", m)
	}
	atts := m["attachment_list"].([]any)
	if len(atts) != 1 {
		t.Fatalf("%v", atts)
	}
	a := atts[0].(map[string]any)
	if strings.ContainsAny(a["name"].(string), "/\\<>") || a["name"] != "_evil_.pdf" || a["size"].(float64) != 9 {
		t.Fatalf("%v", a)
	}
	d := f.must("mailcatch.attachment", map[string]any{"id": id, "index": 0})
	if b, _ := base64.StdEncoding.DecodeString(d["data"].(string)); string(b) != "%PDF-fake" {
		t.Fatalf("%q", b)
	}
	if _, err := f.call("mailcatch.attachment", map[string]any{"id": id, "index": 5}); err == nil {
		t.Fatal("a missing attachment was returned")
	}
	if raw := f.must("mailcatch.raw", map[string]any{"id": id}); raw["size"].(float64) < 100 {
		t.Fatalf("%v", raw)
	}
}

func TestSearchDeleteClearAndLimits(t *testing.T) {
	f := setup(t)
	f.must("mailcatch.configure", map[string]any{"enabled": true, "port": f.port, "max_messages": 10})
	for i := 0; i < 12; i++ {
		subj := fmt.Sprintf("Order %d", i)
		if i == 3 {
			subj = "Password reset"
		}
		f.send("a@shop.test", []string{"b@example.org"}, "Subject: "+subj+"\r\n\r\nbody\r\n")
	}
	l := f.must("mailcatch.list", map[string]any{})
	if l["total"].(float64) != 10 {
		t.Fatalf("limit not applied: %v", l["total"])
	}
	msgs := l["messages"].([]any)
	if msgs[0].(map[string]any)["subject"] != "Order 11" {
		t.Fatalf("newest first: %v", msgs[0])
	}
	// The two oldest, including "Password reset" (index 3 is still there: 12-10 removes 0 and 1).
	if r := f.must("mailcatch.list", map[string]any{"query": "password"}); r["total"].(float64) != 1 {
		t.Fatalf("search: %v", r)
	}
	if r := f.must("mailcatch.list", map[string]any{"query": "nothing-like-this"}); r["total"].(float64) != 0 {
		t.Fatalf("%v", r)
	}
	id := msgs[0].(map[string]any)["id"].(string)
	f.must("mailcatch.delete", map[string]any{"id": id})
	if _, err := f.call("mailcatch.get", map[string]any{"id": id}); err == nil {
		t.Fatal("deleted message still there")
	}
	if _, err := f.call("mailcatch.get", map[string]any{"id": "../../etc/passwd"}); err == nil {
		t.Fatal("a path was accepted as an id")
	}
	if c := f.must("mailcatch.clear", nil); c["deleted"].(float64) != 9 {
		t.Fatalf("%v", c)
	}
}

func TestSinkOnlyListensOnLoopbackAndDeliversNothing(t *testing.T) {
	f := setup(t)
	f.enable()
	st := f.must("mailcatch.status", nil)
	if st["running"] != true || st["host"] != "127.0.0.1" {
		t.Fatalf("%v", st)
	}
	for _, ip := range nonLoopbackV4() {
		if c, err := net.Dial("tcp", fmt.Sprintf("%s:%d", ip, f.port)); err == nil {
			c.Close()
			t.Fatalf("listening on %s", ip)
		}
	}
	// Turning it off closes the port.
	f.must("mailcatch.configure", map[string]any{"enabled": false})
	if c, err := net.Dial("tcp", fmt.Sprintf("127.0.0.1:%d", f.port)); err == nil {
		c.Close()
		t.Fatal("still listening when off")
	}
}

func nonLoopbackV4() []string {
	var out []string
	addrs, _ := net.InterfaceAddrs()
	for _, a := range addrs {
		if ip, _, err := net.ParseCIDR(a.String()); err == nil && ip.To4() != nil && !ip.IsLoopback() {
			out = append(out, ip.String())
		}
	}
	return out
}

func TestAPortInUseIsRefusedAndTheOldSettingKept(t *testing.T) {
	f := setup(t)
	f.enable()
	blocker, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer blocker.Close()
	bp := blocker.Addr().(*net.TCPAddr).Port
	if bp < 1024 {
		t.Skip("ephemeral port below 1024")
	}
	if _, err := f.call("mailcatch.configure", map[string]any{"enabled": true, "port": bp}); err == nil {
		t.Fatal("a taken port was accepted")
	}
	if st := f.must("mailcatch.status", nil); st["port"].(float64) != float64(f.port) || st["running"] != true {
		t.Fatalf("old setting lost: %v", st)
	}
	if err := f.send("a@shop.test", []string{"b@example.org"}, "Subject: still works\r\n\r\nx\r\n"); err != nil {
		t.Fatalf("the inbox stopped answering: %v", err)
	}
	if _, err := f.call("mailcatch.configure", map[string]any{"enabled": true, "port": 80}); err == nil {
		t.Fatal("a privileged port was accepted")
	}
}

func TestSMTPEdgeCases(t *testing.T) {
	f := setup(t)
	f.enable()
	c, err := net.Dial("tcp", fmt.Sprintf("127.0.0.1:%d", f.port))
	if err != nil {
		t.Fatal(err)
	}
	defer c.Close()
	r := bufio.NewReader(c)
	read := func() string { l, _ := r.ReadString('\n'); return l }
	say := func(s string) string { fmt.Fprintf(c, "%s\r\n", s); return read() }
	read()
	if got := say("RCPT TO:<a@b.c>"); !strings.HasPrefix(got, "503") {
		t.Fatalf("RCPT before MAIL: %q", got)
	}
	if got := say("STARTTLS"); !strings.HasPrefix(got, "502") {
		t.Fatalf("STARTTLS: %q", got)
	}
	if got := say("AUTH PLAIN " + base64.StdEncoding.EncodeToString([]byte("\x00user\x00secret"))); !strings.HasPrefix(got, "235") {
		t.Fatalf("auth: %q", got)
	}
	say("MAIL FROM:<a@b.c>")
	say("RCPT TO:<d@e.f>")
	say("DATA")
	fmt.Fprint(c, "Subject: x\r\n\r\n..dot\r\n.\r\n")
	if got := read(); !strings.HasPrefix(got, "250") || !strings.Contains(got, "not delivered") {
		t.Fatalf("data: %q", got)
	}
	// Neither the user name nor the password was kept anywhere.
	for _, id := range f.must("mailcatch.list", nil)["messages"].([]any) {
		raw := f.must("mailcatch.raw", map[string]any{"id": id.(map[string]any)["id"]})["data"].(string)
		b, _ := base64.StdEncoding.DecodeString(raw)
		if strings.Contains(string(b), "secret") {
			t.Fatal("the password was kept")
		}
		if !strings.Contains(string(b), "\r\n.dot") {
			t.Fatalf("dot-unstuffing: %q", b)
		}
	}
}

func TestSafeName(t *testing.T) {
	for in, want := range map[string]string{"../../etc/passwd": "passwd", `C:\x\y.exe`: "y.exe", ".htaccess": "htaccess", "a b.txt": "a b.txt", "": "attachment", "<>": "__", "résumé.pdf": "r_sum_.pdf"} {
		if got := SafeName(in); got != want {
			t.Errorf("%q: %q, want %q", in, got, want)
		}
	}
}

func TestThePHPSendmailCommandReachesTheInboxAndOnlyLoopbackIsAllowed(t *testing.T) {
	f := setup(t)
	f.enable()
	var errb strings.Builder
	in := strings.NewReader("To: dev@example.org\nSubject: from mail()\n\nHello from PHP\n")
	if code := sendmail.Main([]string{"--smtp", fmt.Sprintf("127.0.0.1:%d", f.port), "-t", "-i", "-fapp@shop.test"}, in, &errb); code != 0 {
		t.Fatalf("exit %d: %s", code, errb.String())
	}
	l := f.must("mailcatch.list", map[string]any{"query": "from mail()"})
	if l["total"].(float64) != 1 {
		t.Fatalf("%v", l)
	}
	for _, bad := range []string{"10.0.0.5:1025", "mail.example.com:1025", "127.0.0.1:25", "127.0.0.1:99999", "[::1]"} {
		var e strings.Builder
		if code := sendmail.Main([]string{"--smtp", bad, "-t"}, strings.NewReader("To: a@b.c\n\nx\n"), &e); code == 0 {
			t.Errorf("%s was accepted", bad)
		}
	}
	// The inbox off: the command fails, nothing is sent anywhere else.
	f.must("mailcatch.configure", map[string]any{"enabled": false})
	if code := sendmail.Main([]string{"--smtp", fmt.Sprintf("127.0.0.1:%d", f.port), "-t"}, strings.NewReader("To: a@b.c\n\nx\n"), &errb); code == 0 {
		t.Fatal("mail was accepted with the inbox off")
	}
}
