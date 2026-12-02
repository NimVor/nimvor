package sites

import (
	"context"
	"encoding/json"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/modsec"
	"github.com/NimVor/nimvor/agent/internal/webprotect"
	"github.com/NimVor/nimvor/agent/internal/webserver"
)

// maxPreviewSites bounds one preview call.
const maxPreviewSites = 500

// PreviewApache translates the given websites to Apache virtual hosts without touching the host. A website that fails
// validation is reported as invalid, not skipped.
func (m *Manager) PreviewApache(specs []Spec) []ApachePreview {
	e := m.Env
	out := make([]ApachePreview, 0, len(specs))
	for _, s := range specs {
		if err := s.Normalize(e.Cfg.SitesRoot, e.Cfg.StateDir); err != nil {
			out = append(out, ApachePreview{Domain: s.Domain, Modules: []string{}, Findings: []ApacheFinding{{Domain: s.Domain, Feature: "Website", Level: "invalid", Message: "This website's settings are not valid and cannot be translated: " + err.Error()}}})
			continue
		}
		l := m.layout(s)
		l.ModSecActive = e.Root.Exists(modsec.SitePath(e, s.Domain))
		l.ProtectActive = e.Root.Exists(webprotect.SitePath(e, s.Domain))
		l.ApacheDir = webserver.LiveDir
		out = append(out, RenderApache(s, m.withProtection(l, s.Domain)))
	}
	return out
}

func (m *Manager) registerApachePreview(r *actions.Registry) {
	r.Register(actions.Action{Name: "sites.apache_preview", Description: "Preview the Apache HTTP Server virtual hosts the given websites would have (read-only: nothing is written), with the settings that cannot be translated.", Handler: func(ctx context.Context, p json.RawMessage) (any, error) {
		var in struct {
			Sites []Spec `json:"sites"`
		}
		if err := host.Decode(p, &in); err != nil {
			return nil, err
		}
		if len(in.Sites) > maxPreviewSites {
			return nil, actions.InvalidParams("at most 500 websites can be previewed at once")
		}
		return map[string]any{"previews": m.PreviewApache(in.Sites)}, nil
	}})
}
