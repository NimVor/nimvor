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
