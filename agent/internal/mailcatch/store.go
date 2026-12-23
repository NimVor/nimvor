// Package mailcatch is NimVor's local mail inbox for development: a small SMTP server on the loopback address that
// keeps every message it is given and never delivers it anywhere, and a browsable store of what it caught.
//
// Nothing is relayed: the server has no code that connects out, so a message sent to it cannot reach a real
// recipient, whatever its addresses say. Websites switched to "capture" send their PHP mail() here instead of to the
// mail server (see the sendmail command's --smtp option); an application configured with an SMTP host can use
// 127.0.0.1 and the port shown on the page. The messages are files in NimVor's state folder, readable by root only.
package mailcatch

import (
	"bytes"
	"crypto/rand"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"mime"
	"mime/multipart"
	"mime/quotedprintable"
	"net/mail"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"sync"
	"time"
	"unicode/utf8"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/host"
)

const (
	maxMessageBytes = 25 << 20 // one message
	maxBodyShown    = 1 << 20
	maxAttachment   = 10 << 20 // what may be downloaded through the panel
	maxParts        = 200
	maxDepth        = 10
)

var idRe = regexp.MustCompile(`^[0-9]{8}T[0-9]{6}-[0-9a-f]{12}$`)

// Envelope is what the SMTP conversation said, which the headers may not.
type Envelope struct {
	ID       string    `json:"id"`
	Received time.Time `json:"received"`
	From     string    `json:"mail_from"`
	To       []string  `json:"rcpt_to"`
	Remote   string    `json:"remote,omitempty"`
	Size     int       `json:"size"`
}

// Summary is one line of the inbox.
type Summary struct {
	ID          string    `json:"id"`
	Received    time.Time `json:"received"`
	From        string    `json:"from"`
	To          []string  `json:"to"`
	Subject     string    `json:"subject"`
	Size        int       `json:"size"`
	Attachments int       `json:"attachments"`
	HasHTML     bool      `json:"has_html"`
}

// Attachment is a part that is not the message text.
type Attachment struct {
	Index int    `json:"index"`
	Name  string `json:"name"`
	Type  string `json:"type"`
	Size  int    `json:"size"`
}

// Header is one header line, decoded.
type Header struct {
	Name  string `json:"name"`
	Value string `json:"value"`
}

// Message is a caught message ready to show.
type Message struct {
	Summary
	Envelope    Envelope     `json:"envelope"`
	Headers     []Header     `json:"headers"`
	Text        string       `json:"text"`
	HTML        string       `json:"html"`
	Truncated   bool         `json:"truncated,omitempty"`
	Attachments []Attachment `json:"attachment_list"`
}

type parsed struct {
	msg   Message
	parts [][]byte // attachment bodies, decoded, by index
}

// Store keeps the messages in a folder.
type Store struct {
	env *host.Env
	mu  sync.Mutex
}

func dirOf(env *host.Env) string { return filepath.Join(env.Cfg.StateDir, "mailcatch") }

func newStore(env *host.Env) *Store { return &Store{env: env} }

var (
	idMu   sync.Mutex
	idLast time.Time
)

// newID makes ids that sort by arrival: the time to the second, then the microsecond (never going back, even for two
// messages in the same instant) and some random digits.
func newID(now time.Time) string {
	idMu.Lock()
	now = now.UTC()
	if !now.After(idLast) {
		now = idLast.Add(time.Microsecond)
	}
	idLast = now
	idMu.Unlock()
	b := make([]byte, 4)
	rand.Read(b)
	return now.Format("20060102T150405") + "-" + fmt.Sprintf("%05x", now.Nanosecond()/1000) + hex.EncodeToString(b)[:7]
}

func (s *Store) path(id, ext string) string { return filepath.Join(dirOf(s.env), id+ext) }

// Add stores a message. It is called by the SMTP server only.
func (s *Store) Add(env Envelope, data []byte, limits Config) (string, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	env.ID = newID(s.env.Now())
	env.Received = s.env.Now().UTC()
	env.Size = len(data)
	w := s.env.Writer
	if _, err := w.EnsureDir(dirOf(s.env), 0o700, agentfs.RootOwner); err != nil {
		return "", err
	}
	meta, _ := json.Marshal(env)
	if _, err := w.WriteFile(s.path(env.ID, ".eml"), data, 0o600, agentfs.RootOwner); err != nil {
		return "", err
	}
	if _, err := w.WriteFile(s.path(env.ID, ".json"), meta, 0o600, agentfs.RootOwner); err != nil {
		return "", err
	}
	s.prune(limits)
	return env.ID, nil
}

type fileInfo struct {
	id   string
	size int64
}

func (s *Store) ids() []fileInfo {
	entries, _ := os.ReadDir(s.real(dirOf(s.env)))
	var out []fileInfo
	for _, e := range entries {
		n := e.Name()
		if !strings.HasSuffix(n, ".eml") {
			continue
		}
		id := strings.TrimSuffix(n, ".eml")
		if !idRe.MatchString(id) {
			continue
		}
		if fi, err := e.Info(); err == nil {
			out = append(out, fileInfo{id, fi.Size()})
		}
	}
	sort.Slice(out, func(i, j int) bool { return out[i].id > out[j].id }) // newest first
	return out
}

// prune removes the oldest messages beyond the limits (the caller holds the lock). The newest is always kept.
func (s *Store) prune(c Config) {
	list := s.ids() // newest first
	var total int64
	for _, f := range list {
		total += f.size
	}
	for i := len(list) - 1; i > 0; i-- {
		if len(list) <= c.MaxMessages && total <= int64(c.MaxMB)<<20 {
			break
		}
		total -= list[i].size
		s.removeLocked(list[i].id)
		list = list[:i]
	}
}

func (s *Store) real(p string) string {
	r, err := s.env.Root.Path(p)
	if err != nil {
		return ""
	}
	return r
}

func (s *Store) removeLocked(id string) {
	if !idRe.MatchString(id) {
		return
	}
	os.Remove(s.real(s.path(id, ".eml")))
	os.Remove(s.real(s.path(id, ".json")))
}

// Delete removes one message.
func (s *Store) Delete(id string) error {
	if !idRe.MatchString(id) {
		return actions.InvalidParams("id: not a message id")
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	if _, err := os.Stat(s.real(s.path(id, ".eml"))); err != nil {
		return actions.NotFound("That message is no longer in the inbox.")
	}
	s.removeLocked(id)
	return nil
}

// Clear removes every message and returns how many.
func (s *Store) Clear() int {
	s.mu.Lock()
	defer s.mu.Unlock()
	list := s.ids()
	for _, f := range list {
		s.removeLocked(f.id)
	}
	return len(list)
}

func (s *Store) read(id string) ([]byte, Envelope, error) {
	if !idRe.MatchString(id) {
		return nil, Envelope{}, actions.InvalidParams("id: not a message id")
	}
	b, err := s.env.Root.ReadFile(s.path(id, ".eml"))
	if err != nil {
		return nil, Envelope{}, actions.NotFound("That message is no longer in the inbox.")
	}
	var e Envelope
	if m, err := s.env.Root.ReadFile(s.path(id, ".json")); err == nil {
		json.Unmarshal(m, &e)
	}
	e.ID = id
	if e.Size == 0 {
		e.Size = len(b)
	}
	return b, e, nil
}

// Get parses one message.
func (s *Store) Get(id string) (*Message, error) {
	p, err := s.parse(id)
	if err != nil {
		return nil, err
	}
	return &p.msg, nil
}

func (s *Store) parse(id string) (*parsed, error) {
	raw, env, err := s.read(id)
	if err != nil {
		return nil, err
	}
	return parseMessage(raw, env), nil
}

// Attachment returns one attachment's content.
func (s *Store) Attachment(id string, index int) (Attachment, []byte, error) {
	p, err := s.parse(id)
	if err != nil {
		return Attachment{}, nil, err
	}
	if index < 0 || index >= len(p.parts) {
		return Attachment{}, nil, actions.NotFound("That attachment does not exist.")
	}
	a := p.msg.Attachments[index]
	if a.Size > maxAttachment {
		return a, nil, actions.Failed("That attachment is larger than 10 MB and is not offered for download here.", "")
	}
	return a, p.parts[index], nil
}

// Raw returns the whole message as received.
func (s *Store) Raw(id string) ([]byte, error) {
	b, _, err := s.read(id)
	return b, err
}

// List returns the newest messages first, filtered by a search text.
func (s *Store) List(query string, limit, offset int) (items []Summary, total int, bytes int64) {
	s.mu.Lock()
	list := s.ids()
	s.mu.Unlock()
	q := strings.ToLower(strings.TrimSpace(query))
	for _, f := range list {
		bytes += f.size
		raw, env, err := s.read(f.id)
		if err != nil {
			continue
		}
		p := parseMessage(raw, env)
		if q != "" && !strings.Contains(strings.ToLower(p.msg.From+" "+strings.Join(p.msg.To, " ")+" "+p.msg.Subject+" "+p.msg.Text+" "+env.From+" "+strings.Join(env.To, " ")), q) {
			continue
		}
		total++
		if total > offset && len(items) < limit {
			items = append(items, p.msg.Summary)
		}
	}
	if items == nil {
		items = []Summary{}
	}
	return
}

// Count returns how many messages there are and their size.
func (s *Store) Count() (int, int64) {
	s.mu.Lock()
	defer s.mu.Unlock()
	var total int64
	list := s.ids()
	for _, f := range list {
		total += f.size
	}
	return len(list), total
}

var dec = &mime.WordDecoder{CharsetReader: func(cs string, in io.Reader) (io.Reader, error) {
	return charsetReader(cs, in)
}}

func charsetReader(cs string, in io.Reader) (io.Reader, error) {
	b, err := io.ReadAll(io.LimitReader(in, maxMessageBytes))
	if err != nil {
		return nil, err
	}
	return strings.NewReader(toUTF8(strings.ToLower(cs), b)), nil
}

// toUTF8 converts the few charsets the standard library can read without extra packages; anything else is shown as far
// as it is valid UTF-8, with the rest replaced.
func toUTF8(cs string, b []byte) string {
	switch cs {
	case "iso-8859-1", "latin1", "us-ascii", "ascii", "windows-1252", "cp1252", "iso-8859-15":
		if !utf8.Valid(b) || cs != "us-ascii" {
			if utf8.Valid(b) && cs == "us-ascii" {
				return string(b)
			}
			r := make([]rune, len(b))
			for i, c := range b {
				r[i] = rune(c)
			}
			return string(r)
		}
	}
	return strings.ToValidUTF8(string(b), "\uFFFD")
}

func decodeHeader(s string) string {
	if d, err := dec.DecodeHeader(s); err == nil {
		s = d
	}
	return strings.ToValidUTF8(s, "\uFFFD")
}

func addresses(h mail.Header, key string) []string {
	var out []string
	for _, v := range h[key] {
		if list, err := mail.ParseAddressList(v); err == nil {
			for _, a := range list {
				if a.Name != "" {
					out = append(out, decodeHeader(a.Name)+" <"+a.Address+">")
				} else {
					out = append(out, a.Address)
				}
			}
		} else if v = strings.TrimSpace(v); v != "" {
			out = append(out, decodeHeader(v))
		}
	}
	return out
}

func parseMessage(raw []byte, env Envelope) *parsed {
	p := &parsed{}
	m := &p.msg
	m.Envelope = env
	m.ID, m.Received, m.Size = env.ID, env.Received, len(raw)
	m.To, m.Attachments, m.Headers = []string{}, []Attachment{}, []Header{}
	msg, err := mail.ReadMessage(bytes.NewReader(raw))
	if err != nil {
		// Not a parsable message: show it as text.
		m.Text = toUTF8("utf-8", clip(raw, m))
		m.Subject = "(unreadable message)"
		m.From = env.From
		m.To = append(m.To, env.To...)
		return p
	}
	// Headers in order, as written.
	hdr := raw
	if i := bytes.Index(raw, []byte("\r\n\r\n")); i >= 0 {
		hdr = raw[:i]
	} else if i := bytes.Index(raw, []byte("\n\n")); i >= 0 {
		hdr = raw[:i]
	}
	var cur *Header
	for _, line := range strings.Split(strings.ReplaceAll(string(hdr), "\r\n", "\n"), "\n") {
		if (strings.HasPrefix(line, " ") || strings.HasPrefix(line, "\t")) && cur != nil {
			cur.Value += " " + strings.TrimSpace(line)
			continue
		}
		if n, v, ok := strings.Cut(line, ":"); ok && len(m.Headers) < 200 {
			m.Headers = append(m.Headers, Header{Name: strings.ToValidUTF8(strings.TrimSpace(n), ""), Value: strings.TrimSpace(v)})
			cur = &m.Headers[len(m.Headers)-1]
		}
	}
	for i := range m.Headers {
		m.Headers[i].Value = clipStr(decodeHeader(m.Headers[i].Value), 2000)
	}
	m.Subject = clipStr(decodeHeader(msg.Header.Get("Subject")), 500)
	if f := addresses(msg.Header, "From"); len(f) > 0 {
		m.From = f[0]
	} else {
		m.From = env.From
	}
	m.To = append(m.To, addresses(msg.Header, "To")...)
	m.To = append(m.To, addresses(msg.Header, "Cc")...)
	if len(m.To) == 0 {
		m.To = append(m.To, env.To...)
	}
	walk(p, textproto(msg.Header), msg.Body, 0)
	m.Attachments = append(m.Attachments[:0:0], m.Attachments...)
	m.Summary.Attachments = len(m.Attachments)
	m.HasHTML = m.HTML != ""
	return p
}

type headerGetter func(string) string

func textproto(h mail.Header) headerGetter { return func(k string) string { return h.Get(k) } }

func clip(b []byte, m *Message) []byte {
	if len(b) > maxBodyShown {
		m.Truncated = true
		return b[:maxBodyShown]
	}
	return b
}

func clipStr(s string, n int) string {
	if len(s) > n {
		return strings.ToValidUTF8(s[:n], "") + "…"
	}
	return s
}

func readBody(h headerGetter, r io.Reader) []byte {
	var in io.Reader = r
	switch strings.ToLower(strings.TrimSpace(h("Content-Transfer-Encoding"))) {
	case "base64":
		in = base64.NewDecoder(base64.StdEncoding, &stripNewlines{r})
	case "quoted-printable":
		in = quotedprintable.NewReader(r)
	}
	b, _ := io.ReadAll(io.LimitReader(in, maxMessageBytes))
	return b
}

// stripNewlines lets the base64 decoder read lines with CR and LF and stray spaces.
type stripNewlines struct{ r io.Reader }

func (s *stripNewlines) Read(p []byte) (int, error) {
	n, err := s.r.Read(p)
	j := 0
	for i := 0; i < n; i++ {
		if c := p[i]; c != '\r' && c != '\n' && c != ' ' && c != '\t' {
			p[j] = c
			j++
		}
	}
	return j, err
}

func walk(p *parsed, h headerGetter, body io.Reader, depth int) {
	m := &p.msg
	if depth > maxDepth || len(p.parts) >= maxParts {
		return
	}
	ct, params, err := mime.ParseMediaType(h("Content-Type"))
	if err != nil || ct == "" {
		ct, params = "text/plain", map[string]string{}
	}
	disp, dparams, _ := mime.ParseMediaType(h("Content-Disposition"))
	if strings.HasPrefix(ct, "multipart/") && params["boundary"] != "" {
		mr := multipart.NewReader(body, params["boundary"])
		for i := 0; i < maxParts; i++ {
			part, err := mr.NextRawPart()
			if err != nil {
				break
			}
			ph := part.Header
			walk(p, func(k string) string { return ph.Get(k) }, part, depth+1)
		}
		return
	}
	data := readBody(h, body)
	name := dparams["filename"]
	if name == "" {
		name = params["name"]
	}
	name = decodeHeader(name)
	isText := (ct == "text/plain" || ct == "text/html") && disp != "attachment" && name == ""
	if isText {
		cs := strings.ToLower(params["charset"])
		if cs == "" {
			cs = "utf-8"
		}
		txt := toUTF8(cs, data)
		if len(txt) > maxBodyShown {
			txt, m.Truncated = txt[:maxBodyShown], true
		}
		if ct == "text/html" && m.HTML == "" {
			m.HTML = strings.ToValidUTF8(txt, "\uFFFD")
		} else if ct == "text/plain" && m.Text == "" {
			m.Text = txt
		}
		return
	}
	if ct == "message/rfc822" && disp != "attachment" {
		name = "forwarded-message.eml"
	}
	if name == "" {
		name = "part-" + fmt.Sprint(len(p.parts)+1)
	}
	m.Attachments = append(m.Attachments, Attachment{Index: len(p.parts), Name: SafeName(name), Type: ct, Size: len(data)})
	p.parts = append(p.parts, data)
}

var unsafeName = regexp.MustCompile(`[^A-Za-z0-9._ -]`)

// SafeName makes an attachment's name harmless as a download name: no folders, no control or unusual characters, no
// leading dot, bounded length.
func SafeName(n string) string {
	n = strings.ToValidUTF8(n, "")
	if i := strings.LastIndexAny(n, `/\`); i >= 0 {
		n = n[i+1:]
	}
	n = unsafeName.ReplaceAllString(n, "_")
	n = strings.Trim(n, ". ")
	if len(n) > 100 {
		n = n[len(n)-100:]
	}
	if n == "" {
		n = "attachment"
	}
	return n
}
