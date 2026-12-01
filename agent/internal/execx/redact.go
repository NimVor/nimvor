package execx

import (
	"bytes"
	"context"
	"io"
)

// Secrets (a registration token, a licence key) reach a provider's own client as an argument. Whatever that client
// prints back, an error message built from it, or a log line must never contain them. RunRedacted runs a command through
// any Runner and removes every secret from what comes out: the captured output, the streamed output (line by line, so a
// secret is never split across two writes) and the text of the error. Nothing here stores the secrets: they live only
// in the caller's variables for the length of the call.

// Hidden is what a removed secret is replaced with.
const Hidden = "[hidden]"

// MinSecret is the shortest secret that is hidden: shorter strings would also match ordinary words in the output.
const MinSecret = 6

func redactBytes(b []byte, secrets []string) []byte {
	for _, s := range secrets {
		if len(s) >= MinSecret {
			b = bytes.ReplaceAll(b, []byte(s), []byte(Hidden))
		}
	}
	return b
}

// Redact returns s with every secret replaced.
func Redact(s string, secrets []string) string { return string(redactBytes([]byte(s), secrets)) }

type redactWriter struct {
	w       io.Writer
	secrets []string
	buf     []byte
}

func (r *redactWriter) Write(p []byte) (int, error) {
	r.buf = append(r.buf, p...)
	for {
		i := bytes.IndexByte(r.buf, '\n')
		if i < 0 {
			break
		}
		line := redactBytes(append([]byte(nil), r.buf[:i+1]...), r.secrets)
		if _, err := r.w.Write(line); err != nil {
			return len(p), err
		}
		r.buf = r.buf[i+1:]
	}
	// A very long line without a newline is not held for ever. Everything up to the last (longest secret - 1) bytes is
	// written, after the whole buffer was redacted: a secret that straddles the cut is replaced first (so it can never be
	// written in two halves), and what stays back is shorter than any secret, so it can only be the start of one that the
	// next write completes.
	if len(r.buf) > 64<<10 {
		keep := 0
		for _, sec := range r.secrets {
			if len(sec) >= MinSecret && len(sec) > keep {
				keep = len(sec)
			}
		}
		clean := redactBytes(append([]byte(nil), r.buf...), r.secrets)
		hold := keep - 1
		if hold < 0 {
			hold = 0
		}
		if cut := len(clean) - hold; cut > 0 {
			if _, err := r.w.Write(clean[:cut]); err != nil {
				return len(p), err
			}
			r.buf = append([]byte(nil), clean[cut:]...)
		} else {
			r.buf = clean
		}
	}
	return len(p), nil
}

func (r *redactWriter) flush() {
	if len(r.buf) > 0 {
		r.w.Write(redactBytes(append([]byte(nil), r.buf...), r.secrets))
		r.buf = nil
	}
}

type redactedError struct {
	err error
	msg string
}

func (e *redactedError) Error() string { return e.msg }
func (e *redactedError) Unwrap() error { return e.err }

// RunRedacted is Runner.RunWith that never lets a secret out. The arguments (which hold the secret) are the caller's.
func RunRedacted(ctx context.Context, r Runner, id string, secrets []string, o Opts, args ...string) ([]byte, error) {
	var rw *redactWriter
	if o.Output != nil {
		rw = &redactWriter{w: o.Output, secrets: secrets}
		o.Output = rw
	}
	out, err := r.RunWith(ctx, id, o, args...)
	if rw != nil {
		rw.flush()
	}
	out = redactBytes(out, secrets)
	if err != nil {
		if msg := Redact(err.Error(), secrets); msg != err.Error() {
			err = &redactedError{err: err, msg: msg}
		}
	}
	return out, err
}
