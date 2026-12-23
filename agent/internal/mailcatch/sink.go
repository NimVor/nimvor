package mailcatch

import (
	"bufio"
	"context"
	"encoding/base64"
	"fmt"
	"io"
	"net"
	"strings"
	"sync"
	"time"

	"github.com/NimVor/nimvor/agent/internal/host"
)

const (
	maxRecipients = 100
	maxConns      = 20
	sessionLimit  = 5 * time.Minute
	lineLimit     = 4096
)

// Sink is the SMTP server of the inbox. It listens on the loopback address only and has no way to send anything out.
type Sink struct {
	env   *host.Env
	store *Store
	mu    sync.Mutex
	ln    net.Listener
	port  int
	conns chan struct{}
	// active are the open connections: stopping the server closes them (a session ends when its connection does).
	active map[net.Conn]struct{}
}

var (
	sinkMu sync.Mutex
	sink   *Sink
)

// theSink returns the one inbox of this agent.
func theSink(env *host.Env) *Sink {
	sinkMu.Lock()
	defer sinkMu.Unlock()
	if sink == nil || sink.env != env {
		sink = &Sink{env: env, store: newStore(env), conns: make(chan struct{}, maxConns), active: map[net.Conn]struct{}{}}
	}
	return sink
}

// Running reports whether the server is listening, and where.
func (s *Sink) Running() (bool, int) {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.ln != nil, s.port
}

// Apply makes the server match the configuration: listening on the chosen port when enabled, stopped otherwise.
func (s *Sink) Apply(c Config) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.ln != nil && (!c.Enabled || s.port != c.Port) {
		s.ln.Close()
		s.ln = nil
		for conn := range s.active {
			conn.Close()
		}
	}
	if !c.Enabled || s.ln != nil {
		return nil
	}
	ln, err := net.Listen("tcp", fmt.Sprintf("127.0.0.1:%d", c.Port))
	if err != nil {
		return err
	}
	s.ln, s.port = ln, c.Port
	go s.serve(ln)
	return nil
}

func (s *Sink) serve(ln net.Listener) {
	for {
		c, err := ln.Accept()
		if err != nil {
			return
		}
		select {
		case s.conns <- struct{}{}:
		default:
			c.Write([]byte("421 4.3.2 too many connections\r\n"))
			c.Close()
			continue
		}
		s.mu.Lock()
		s.active[c] = struct{}{}
		s.mu.Unlock()
		go func() {
			defer func() {
				s.mu.Lock()
				delete(s.active, c)
				s.mu.Unlock()
				<-s.conns
			}()
			s.session(c)
		}()
	}
}

type session struct {
	conn net.Conn
	r    *bufio.Reader
	w    *bufio.Writer
}

func (x *session) reply(format string, a ...any) {
	fmt.Fprintf(x.w, format+"\r\n", a...)
	x.w.Flush()
}

// line reads one command line, bounded.
func (x *session) line() (string, error) {
	var b []byte
	for {
		chunk, isPrefix, err := x.r.ReadLine()
		if err != nil {
			return "", err
		}
		b = append(b, chunk...)
		if len(b) > lineLimit {
			return "", fmt.Errorf("line too long")
		}
		if !isPrefix {
			return string(b), nil
		}
	}
}

func addrOf(arg string) string {
	i, j := strings.IndexByte(arg, '<'), strings.IndexByte(arg, '>')
	if i < 0 || j < i {
		return ""
	}
	return strings.TrimSpace(arg[i+1 : j])
}

// session speaks just enough SMTP for PHP, frameworks and mail libraries. Sign-in is accepted with any credentials
// (they are not kept): nothing here relays, so there is nothing to protect with a password.
func (s *Sink) session(conn net.Conn) {
	defer conn.Close()
	conn.SetDeadline(time.Now().Add(sessionLimit))
	x := &session{conn: conn, r: bufio.NewReaderSize(conn, 8192), w: bufio.NewWriter(conn)}
	x.reply("220 nimvor mail inbox (messages are kept here and never delivered)")
	var from string
	var rcpts []string
	have := false
	reset := func() { from, rcpts, have = "", nil, false }
	for {
		l, err := x.line()
		if err != nil {
			return
		}
		verb, arg, _ := strings.Cut(l, " ")
		switch strings.ToUpper(verb) {
		case "EHLO":
			x.reply("250-nimvor")
			x.reply("250-8BITMIME")
			x.reply("250-SIZE %d", maxMessageBytes)
			x.reply("250-AUTH PLAIN LOGIN")
			x.reply("250 SMTPUTF8")
		case "HELO":
			x.reply("250 nimvor")
		case "AUTH":
			if !x.auth(arg) {
				return
			}
		case "MAIL":
			if !strings.HasPrefix(strings.ToUpper(strings.TrimSpace(arg)), "FROM:") {
				x.reply("501 5.5.4 syntax: MAIL FROM:<address>")
				continue
			}
			reset()
			from, have = addrOf(arg), true
			x.reply("250 2.1.0 ok")
		case "RCPT":
			if !have {
				x.reply("503 5.5.1 MAIL first")
				continue
			}
			if !strings.HasPrefix(strings.ToUpper(strings.TrimSpace(arg)), "TO:") {
				x.reply("501 5.5.4 syntax: RCPT TO:<address>")
				continue
			}
			if len(rcpts) >= maxRecipients {
				x.reply("452 4.5.3 too many recipients")
				continue
			}
			rcpts = append(rcpts, addrOf(arg))
			x.reply("250 2.1.5 ok")
		case "DATA":
			if !have || len(rcpts) == 0 {
				x.reply("503 5.5.1 MAIL and RCPT first")
				continue
			}
			x.reply("354 end with <CRLF>.<CRLF>")
			data, err := readData(x.r)
			if err != nil {
				x.reply("552 5.3.4 message too large (limit %d MB)", maxMessageBytes>>20)
				return
			}
			remote := conn.RemoteAddr().String()
			id, err := s.store.Add(Envelope{From: from, To: rcpts, Remote: remote}, data, Load(s.env))
			if err != nil {
				x.reply("451 4.3.0 could not keep the message")
				reset()
				continue
			}
			x.reply("250 2.0.0 kept as %s (not delivered)", id)
			reset()
		case "RSET":
			reset()
			x.reply("250 2.0.0 ok")
		case "NOOP":
			x.reply("250 2.0.0 ok")
		case "VRFY", "EXPN":
			x.reply("252 2.5.2 not checked")
		case "QUIT":
			x.reply("221 2.0.0 bye")
			return
		default:
			x.reply("502 5.5.2 command not recognised")
		}
	}
}

// auth accepts PLAIN and LOGIN with any credentials, reading and discarding them. It reports false when the
// conversation broke.
func (x *session) auth(arg string) bool {
	mech, rest, _ := strings.Cut(strings.TrimSpace(arg), " ")
	readB64 := func() bool {
		l, err := x.line()
		if err != nil {
			return false
		}
		_, e := base64.StdEncoding.DecodeString(strings.TrimSpace(l))
		return e == nil || l == "*"
	}
	switch strings.ToUpper(mech) {
	case "PLAIN":
		if rest == "" {
			x.reply("334 ")
			if !readB64() {
				return false
			}
		}
	case "LOGIN":
		if rest == "" {
			x.reply("334 VXNlcm5hbWU6")
			if !readB64() {
				return false
			}
		}
		x.reply("334 UGFzc3dvcmQ6")
		if !readB64() {
			return false
		}
	default:
		x.reply("504 5.5.4 mechanism not supported")
		return true
	}
	x.reply("235 2.7.0 ok (any sign-in is accepted; nothing is delivered)")
	return true
}

// readData reads a DATA body up to the lone dot, undoing dot-stuffing, bounded.
func readData(r *bufio.Reader) ([]byte, error) {
	var out []byte
	for {
		line, err := r.ReadString('\n')
		if err != nil {
			return nil, err
		}
		t := strings.TrimRight(line, "\r\n")
		if t == "." {
			return out, nil
		}
		if strings.HasPrefix(t, ".") {
			t = t[1:]
		}
		out = append(out, t...)
		out = append(out, '\r', '\n')
		if len(out) > maxMessageBytes {
			// Read and drop the rest so the client gets the answer.
			io.Copy(io.Discard, io.LimitReader(r, 1<<20))
			return nil, fmt.Errorf("too large")
		}
	}
}

// Start applies the saved configuration (called when the agent starts).
func Start(ctx context.Context, env *host.Env) error {
	s := theSink(env)
	err := s.Apply(Load(env))
	go func() {
		<-ctx.Done()
		s.Apply(Config{})
	}()
	return err
}
