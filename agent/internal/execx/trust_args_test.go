package execx

import (
	"context"
	"errors"
	"testing"
)

func TestTrustStoreToolsTakeOnlyFixedArguments(t *testing.T) {
	f := &FakeRunner{Outputs: map[string]string{"update-ca-certificates": "", "update-ca-certificates --fresh": "", "update-ca-trust extract": ""}}
	ok := [][]string{{"update-ca-certificates"}, {"update-ca-certificates", "--fresh"}, {"update-ca-trust", "extract"}}
	for _, c := range ok {
		if _, err := f.Run(context.Background(), c[0], c[1:]...); err != nil {
			t.Errorf("%v must be allowed: %v", c, err)
		}
	}
	bad := [][]string{{"update-ca-certificates", "--etccertsdir", "/tmp/x"}, {"update-ca-certificates", "--fresh", "-v"}, {"update-ca-trust"}, {"update-ca-trust", "extract", "--output", "/tmp/x"}, {"update-ca-trust", "force-enable"}}
	for _, c := range bad {
		if _, err := f.Run(context.Background(), c[0], c[1:]...); !errors.Is(err, ErrNotAllowed) {
			t.Errorf("%v must be refused, got %v", c, err)
		}
	}
}
