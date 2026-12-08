package acmedns

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"testing"
)

// fakeCloudflare keeps one zone, example.com, and its TXT records.
func fakeCloudflare(t *testing.T) (*Cloudflare, *map[string]string) {
	t.Helper()
	var mu sync.Mutex
	recs := map[string]string{} // id → content
	n := 0
	reply := func(w http.ResponseWriter, ok bool, result any, msg string) {
		b, _ := json.Marshal(result)
		e := `[]`
		if !ok {
			e = `[{"code":9109,"message":"` + msg + `"}]`
		}
		w.Write([]byte(`{"success":` + map[bool]string{true: "true", false: "false"}[ok] + `,"errors":` + e + `,"result":` + string(b) + `}`))
	}
	mux := http.NewServeMux()
	mux.HandleFunc("/user/tokens/verify", func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer good-token" {
			w.WriteHeader(401)
			reply(w, false, nil, "Invalid API Token")
			return
		}
		reply(w, true, map[string]string{"status": "active"}, "")
	})
	mux.HandleFunc("/zones", func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Query().Get("name") == "example.com" {
			reply(w, true, []map[string]string{{"id": "zone1", "name": "example.com"}}, "")
			return
		}
		reply(w, true, []any{}, "")
	})
	mux.HandleFunc("/zones/zone1/dns_records", func(w http.ResponseWriter, r *http.Request) {
		mu.Lock()
		defer mu.Unlock()
		switch r.Method {
		case http.MethodPost:
			var in map[string]any
			json.NewDecoder(r.Body).Decode(&in)
			if in["name"] != "_acme-challenge.example.com" && in["name"] != "_acme-challenge.sub.example.com" {
				reply(w, false, nil, "bad name")
				return
			}
			n++
			id := "rec" + string(rune('0'+n))
			recs[id] = in["content"].(string)
			reply(w, true, map[string]string{"id": id}, "")
		case http.MethodGet:
			var out []map[string]string
			for id, c := range recs {
				out = append(out, map[string]string{"id": id, "content": c})
			}
			reply(w, true, out, "")
		}
	})
	mux.HandleFunc("/zones/zone1/dns_records/", func(w http.ResponseWriter, r *http.Request) {
		mu.Lock()
		defer mu.Unlock()
		delete(recs, strings.TrimPrefix(r.URL.Path, "/zones/zone1/dns_records/"))
		reply(w, true, map[string]string{"id": "x"}, "")
	})
	srv := httptest.NewServer(mux)
	t.Cleanup(srv.Close)
	return &Cloudflare{Token: "good-token", Base: srv.URL}, &recs
}

func TestCloudflareAddsAndRemovesTheChallengeRecords(t *testing.T) {
	c, recs := fakeCloudflare(t)
	ctx := context.Background()
	if err := c.Verify(ctx, "sub.example.com"); err != nil {
		t.Fatalf("verify: %v", err)
	}
	// A certificate for example.com and *.example.com needs two values at the same name.
	for _, v := range []string{"value-one", "value-two"} {
		if err := c.AddTXT(ctx, "example.com", v); err != nil {
			t.Fatal(err)
		}
	}
	if len(*recs) != 2 {
		t.Fatalf("records = %v", *recs)
	}
	if err := c.RemoveTXT(ctx, "example.com", "value-one"); err != nil {
		t.Fatal(err)
	}
	if len(*recs) != 1 {
		t.Fatalf("only the named value goes: %v", *recs)
	}
	for _, v := range *recs {
		if v != "value-two" {
			t.Errorf("the wrong record was removed: %s", v)
		}
	}
	c.RemoveTXT(ctx, "example.com", "value-two")
	if len(*recs) != 0 {
		t.Errorf("left over: %v", *recs)
	}
}

func TestCloudflareSaysWhyItCannotHelp(t *testing.T) {
	c, _ := fakeCloudflare(t)
	if err := c.AddTXT(context.Background(), "unknown.org", "v"); err == nil || !strings.Contains(err.Error(), "no zone for unknown.org") {
		t.Errorf("a domain that is not in the account: %v", err)
	}
	bad := &Cloudflare{Token: "wrong", Base: c.Base}
	if err := bad.Verify(context.Background(), "example.com"); err == nil || !strings.Contains(err.Error(), "Invalid API Token") {
		t.Errorf("a wrong token: %v", err)
	}
}
