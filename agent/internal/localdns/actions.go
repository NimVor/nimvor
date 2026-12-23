package localdns

import (
	"context"
	"encoding/json"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/localca"
)

// EntryStatus is an entry with what this computer does with it now.
type EntryStatus struct {
	Entry
	Method    string `json:"method"`
	Resolves  bool   `json:"resolves"`
	Cert      bool   `json:"certificate"`
	CertID    string `json:"certificate_id,omitempty"`
	Wildcards bool   `json:"-"`
}

func certNames(e Entry) []string {
	if e.Wildcard {
		return []string{e.Name, "*." + e.Name}
	}
	return []string{e.Name}
}

// Status lists the managed names, whether each resolves and has a certificate, and how this computer resolves names.
func Status(ctx context.Context, env *host.Env) map[string]any {
	st := load(env)
	list := []EntryStatus{}
	cctx, cancel := context.WithTimeout(ctx, 10*time.Second)
	defer cancel()
	for _, e := range st.Entries {
		es := EntryStatus{Entry: e, Method: e.Method()}
		var got []string
		var err error
		if e.Wildcard {
			got, err = ask(cctx, e.Name)
		} else {
			got, err = systemLookup(cctx, env, e.Name)
		}
		if err == nil && hasAddr(got, e.Address) {
			es.Resolves = true
		}
		if id, ok := localca.Covered(env, certNames(e)); ok {
			es.Cert, es.CertID = true, id
		}
		list = append(list, es)
	}
	return map[string]any{
		"entries":  list,
		"stack":    detect(ctx, env),
		"ca":       localca.Status(env),
		"suffixes": []string{"test", "localhost", "internal", "lan", "example", "home.arpa"},
	}
}

type removeReq struct {
	Name string `json:"name"`
}

type certReq struct {
	Name     string `json:"name"`
	CreateCA bool   `json:"create_ca,omitempty"`
}

// Register adds the local-domain actions.
func Register(r *actions.Registry, env *host.Env) {
	r.Register(actions.Action{Name: "localdns.status", Description: "The local domain names NimVor manages (project.test and the like): whether each resolves on this computer and has a certificate from the local CA, and how this computer resolves names (systemd-resolved, dnsmasq, other) including whether wildcard names are possible. Changes nothing.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		return Status(ctx, env), nil
	}})

	r.Register(actions.Action{Name: "localdns.plan", Description: "What adding a local domain would do, without changing anything: the mechanism (hosts file or dnsmasq for a wildcard), conflicts with the hosts file, the host name or existing entries, and warnings.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in Request
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		return buildPlan(ctx, env, in)
	}})

	r.Register(actions.Action{Name: "localdns.add", Mutating: true, Timeout: time.Minute, Description: "Make a local domain name resolve on this computer to this computer or a private address: an exact name through a marked block of /etc/hosts, a wildcard through a dnsmasq drop-in when dnsmasq answers this computer's lookups. Backs up, validates, applies and checks the name resolves; restores the previous files on failure. Only names NimVor added are ever changed.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in Request
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		return Add(ctx, env, in)
	}})

	r.Register(actions.Action{Name: "localdns.remove", Mutating: true, Timeout: time.Minute, Description: "Stop making a local domain name resolve. Removes only a name NimVor added; other names, websites and hosts-file lines are not touched.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in removeReq
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		return Remove(ctx, env, in.Name)
	}})

	r.Register(actions.Action{Name: "localdns.certificate", Mutating: true, Timeout: time.Minute, Description: "Make sure the local CA has a certificate covering a managed local domain (and everything below it for a wildcard), issuing one if needed. The private key stays on the server; the certificate is chosen for a website under SSL.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in certReq
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		n, _, err := Normalize(in.Name)
		if err != nil {
			return nil, err
		}
		for _, e := range load(env).Entries {
			if e.Name == n {
				lf, err := localca.EnsureLeaf(env, "local-domain:"+n, certNames(e), in.CreateCA)
				if err != nil {
					return nil, err
				}
				return map[string]any{"id": lf.ID, "issued": lf.Issued, "names": certNames(e)}, nil
			}
		}
		return nil, actions.NotFound(n + " is not one of NimVor's local domains; add it first.")
	}})
}
