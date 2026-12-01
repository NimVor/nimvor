package execx

import (
	"bytes"
	"context"
	"errors"
	"strings"
	"testing"
)

const secret = "abcd1234efgh5678"

func TestRunRedactedHidesTheSecretEverywhere(t *testing.T) {
	f := &FakeRunner{
		Outputs: map[string]string{"kcarectl --register " + secret: "error: invalid token " + secret + "\nsecond " + secret + " line\n"},
		Errors:  map[string]error{"kcarectl --register " + secret: errors.New("exit status 1: bad token " + secret)},
	}
	var streamed bytes.Buffer
	out, err := RunRedacted(context.Background(), f, "kcarectl", []string{secret}, Opts{Output: &streamed}, "--register", secret)
	for name, s := range map[string]string{"captured": string(out), "streamed": streamed.String(), "error": err.Error()} {
		if strings.Contains(s, secret) {
			t.Errorf("%s output holds the secret: %q", name, s)
		}
		if !strings.Contains(s, Hidden) {
			t.Errorf("%s output does not say it was hidden: %q", name, s)
		}
	}
	if !errors.Is(err, err) || err.Error() == "" {
		t.Error("the error is kept")
	}
}

func TestRedactingWriterHandlesASecretSplitAcrossWrites(t *testing.T) {
	var got bytes.Buffer
	w := &redactWriter{w: &got, secrets: []string{secret}}
	w.Write([]byte("token abcd12"))
	w.Write([]byte("34efgh5678 end\n"))
	w.Write([]byte("tail without newline " + secret))
	w.flush()
	if strings.Contains(got.String(), secret) || !strings.Contains(got.String(), "token "+Hidden+" end\n") || !strings.HasSuffix(got.String(), Hidden) {
		t.Errorf("%q", got.String())
	}
}

func TestShortSecretsAreNotHiddenAndNilOutputIsFine(t *testing.T) {
	if Redact("a token abc here", []string{"abc"}) != "a token abc here" {
		t.Error("a secret shorter than MinSecret would hide ordinary words")
	}
	f := &FakeRunner{Outputs: map[string]string{"kcarectl --info": "ok " + secret}}
	out, err := RunRedacted(context.Background(), f, "kcarectl", []string{secret}, Opts{}, "--info")
	if err != nil || strings.Contains(string(out), secret) {
		t.Errorf("%q %v", out, err)
	}
}

// A secret must never be written in two halves, wherever the buffer is cut. The buffer is flushed once it passes 64 KiB, keeping
// back (longest secret - 1) bytes: a secret that starts before that point and ends after it straddles the cut. Every such position
// is tried (1 to len-1 bytes after the secret's start), with the data arriving in one write and in two.
func TestRedactingWriterNeverSplitsASecretAtTheCutOfALongLine(t *testing.T) {
	for after := 1; after < len(secret); after++ { // bytes of the line that follow the secret
		for _, split := range []bool{false, true} {
			var got bytes.Buffer
			w := &redactWriter{w: &got, secrets: []string{secret}}
			total := (64 << 10) + 1
			pad := strings.Repeat("x", total-len(secret)-after)
			line := pad + secret + strings.Repeat("y", after)
			if split {
				w.Write([]byte(line[:len(pad)+5])) // the secret itself arrives in two writes
				w.Write([]byte(line[len(pad)+5:]))
			} else {
				w.Write([]byte(line))
			}
			w.Write([]byte(" tail " + secret + "\n"))
			w.flush()
			out := got.String()
			if strings.Contains(out, secret) {
				t.Fatalf("after=%d split=%v: the secret was written", after, split)
			}
			// No piece of the secret (four characters or more: shorter ones occur in ordinary words) may be left outside the marker.
			rest := strings.ReplaceAll(out, Hidden, "")
			for i := 0; i+4 <= len(secret); i++ {
				for j := i + 4; j <= len(secret); j++ {
					if strings.Contains(rest, secret[i:j]) {
						t.Fatalf("after=%d split=%v: part of a secret (%q) is left outside the marker", after, split, secret[i:j])
					}
				}
			}
			if strings.Count(out, Hidden) != 2 {
				t.Fatalf("after=%d split=%v: both occurrences must be hidden, got %d markers", after, split, strings.Count(out, Hidden))
			}
		}
	}
}

// Many tiny writes (a client that prints one byte at a time), several secrets, a secret that overlaps another.
func TestRedactingWriterByteAtATimeAndSeveralSecrets(t *testing.T) {
	var got bytes.Buffer
	w := &redactWriter{w: &got, secrets: []string{secret, "second-secret-key-99"}}
	text := "register " + secret + " and second-secret-key-99, again " + secret + "\nend"
	for i := 0; i < len(text); i++ {
		w.Write([]byte{text[i]})
	}
	w.flush()
	out := got.String()
	if strings.Contains(out, secret) || strings.Contains(out, "second-secret") || strings.Count(out, Hidden) != 3 {
		t.Errorf("%q", out)
	}
	if !strings.HasPrefix(out, "register "+Hidden+" and "+Hidden+", again "+Hidden+"\nend") {
		t.Errorf("the text around the secrets is kept: %q", out)
	}
}

func TestRedactingWriterPassesUnrelatedOutputThroughUnchanged(t *testing.T) {
	var got bytes.Buffer
	w := &redactWriter{w: &got, secrets: []string{secret}}
	in := strings.Repeat("ordinary output line\n", 5000) + "no newline at the end"
	w.Write([]byte(in))
	w.flush()
	if got.String() != in {
		t.Errorf("output without a secret changed (%d bytes in, %d out)", len(in), got.Len())
	}
}
