package localca

import (
	"bytes"
	"context"
	"crypto/x509"
	"encoding/pem"
	"fmt"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
)

// TrustState is what is known about the CA in the system trust store.
//
//	no_ca                  there is no local CA
//	not_installed          NimVor's anchor file is not there
//	installed_unverified   the anchor file is there but the system bundle does
//	                       not contain the CA: the tool did not run or failed
//	stale                  the anchor file holds a different (older) CA
//	trusted                the system bundle contains the current CA
//	tool_missing           the distribution's tool is not installed
//
// "trusted" is only ever reported after reading the bundle the system's
// programs use and finding the CA certificate in it.
type TrustState struct {
	State      string `json:"state"`
	Trusted    bool   `json:"trusted"`
	Mechanism  string `json:"mechanism"`
	AnchorFile string `json:"anchor_file"`
	Command    string `json:"command"`
	Bundle     string `json:"bundle,omitempty"`
	// Managed is false when the CA is in the bundle without NimVor's anchor
	// file (someone installed it another way).
	Managed bool   `json:"managed"`
	Message string `json:"message"`
	Package string `json:"package,omitempty"`
}

func (s store) trustState() TrustState {
	t := s.env.M.Trust
	st := TrustState{Mechanism: t.Name, AnchorFile: t.AnchorFile, Command: t.UpdateCommand, Package: t.Package}
	ca, _, _, err := s.loadCA()
	if err != nil {
		st.State, st.Message = "no_ca", "There is no local CA."
		return st
	}
	inBundle, bundle := s.inBundle(ca)
	st.Bundle = bundle
	anchored, same := false, false
	if b, err := s.env.Root.ReadFile(t.AnchorFile); err == nil {
		anchored = true
		if c, err := ParseCertPEM(b); err == nil && bytes.Equal(c.Raw, ca.Raw) {
			same = true
		}
	}
	switch {
	case inBundle:
		st.State, st.Trusted, st.Managed = "trusted", true, anchored && same
		st.Message = "The CA is in the system trust store, so tools that use it (curl, git, Python, Go) trust certificates it signed. Browsers keep their own lists: see the steps for your browser."
	case anchored && !same:
		st.State, st.Message = "stale", "The trust store holds an older NimVor CA. Install the current one to replace it."
	case anchored:
		st.State, st.Message = "installed_unverified", "The CA file was placed in the trust store, but the system bundle does not contain it yet. It is not trusted."
	case !s.env.Runner.Available(t.UpdateCommand):
		st.State, st.Message = "tool_missing", fmt.Sprintf("%s is not installed, so the CA cannot be added to the system trust store. Install the %s package first.", t.UpdateCommand, t.Package)
	default:
		st.State, st.Message = "not_installed", "The CA is not in the system trust store. Certificates it signs show a warning until you trust it."
	}
	return st
}

// inBundle looks for the CA in the first existing bundle.
func (s store) inBundle(ca *x509.Certificate) (bool, string) {
	for _, p := range s.env.M.Trust.Bundles {
		b, err := s.env.Root.ReadFile(p)
		if err != nil {
			continue
		}
		for {
			var blk *pem.Block
			blk, b = pem.Decode(b)
			if blk == nil {
				break
			}
			if blk.Type == "CERTIFICATE" && bytes.Equal(blk.Bytes, ca.Raw) {
				return true, p
			}
		}
		return false, p
	}
	return false, ""
}

// trustInstall puts the CA certificate in the system trust store and
// verifies it; on any failure the previous state is restored.
func (s store) trustInstall(ctx context.Context) (TrustState, error) {
	t := s.env.M.Trust
	ca, _, certPEM, err := s.loadCA()
	if err != nil {
		return TrustState{}, err
	}
	if !s.env.Runner.Available(t.UpdateCommand) {
		return s.trustState(), actions.Failed(fmt.Sprintf("%s is not installed on this server.", t.UpdateCommand), "Install the "+t.Package+" package, then try again.")
	}
	if cur := s.trustState(); cur.Trusted && cur.Managed {
		return cur, nil
	}
	parent := t.AnchorFile[:strings.LastIndex(t.AnchorFile, "/")]
	if !s.env.Root.IsDir(parent) {
		return s.trustState(), actions.Failed("The system trust store folder does not exist.", parent+" is missing; install the "+t.Package+" package.")
	}
	prior, err := s.env.Writer.Snapshot(t.AnchorFile)
	if err != nil {
		return s.trustState(), actions.Failed("The trust store could not be read.", err.Error())
	}
	if prior.Exists && !s.ownsAnchor(prior.Data, ca) {
		return s.trustState(), actions.Conflict("A certificate that NimVor did not install is already at " + t.AnchorFile + ". NimVor will not replace it; move or remove that file first.")
	}
	rollback := func() {
		s.env.Writer.Restore(t.AnchorFile, prior)
		if prior.Exists {
			s.env.Runner.Run(ctx, t.UpdateCommand, t.UpdateArgs...)
		} else {
			s.env.Runner.Run(ctx, t.UpdateCommand, t.RemoveArgs...)
		}
	}
	if _, err := s.env.Writer.WriteFile(t.AnchorFile, certPEM, 0o644, agentfs.RootOwner); err != nil {
		return s.trustState(), actions.Failed("The CA could not be added to the trust store.", err.Error())
	}
	// A replaced CA must also leave the bundle: update-ca-certificates only
	// drops removed anchors with --fresh.
	args := t.UpdateArgs
	if prior.Exists && len(t.RemoveArgs) > 0 && t.UpdateCommand == "update-ca-certificates" {
		args = t.RemoveArgs
	}
	if out, err := s.env.Runner.Run(ctx, t.UpdateCommand, args...); err != nil {
		rollback()
		return s.trustState(), actions.Failed("The system trust store could not be updated. Nothing was changed.", string(out)+" "+err.Error())
	}
	if ok, _ := s.inBundle(ca); !ok {
		rollback()
		return s.trustState(), actions.Failed("The CA was added, but the system bundle does not contain it, so it is not trusted. Nothing was changed.", "The trust store tool finished without error but the certificate is missing from the bundle it builds.")
	}
	s.rememberInstalled(ca)
	return s.trustState(), nil
}

// ownsAnchor reports whether the anchor file's certificate is one NimVor
// installed (or is the current CA).
func (s store) ownsAnchor(data []byte, ca *x509.Certificate) bool {
	c, err := ParseCertPEM(data)
	if err != nil {
		return false
	}
	if bytes.Equal(c.Raw, ca.Raw) {
		return true
	}
	f := Fingerprint(c)
	for _, i := range s.caMeta().Installed {
		if i == f {
			return true
		}
	}
	return false
}

func (s store) rememberInstalled(ca *x509.Certificate) {
	m := s.caMeta()
	f := Fingerprint(ca)
	for _, i := range m.Installed {
		if i == f {
			return
		}
	}
	m.Installed = append(m.Installed, f)
	if len(m.Installed) > 20 {
		m.Installed = m.Installed[len(m.Installed)-20:]
	}
	s.saveCAMeta(m)
}

// trustRemove takes NimVor's CA out of the system trust store.
func (s store) trustRemove(ctx context.Context) (TrustState, error) {
	t := s.env.M.Trust
	if !s.env.Root.Exists(t.AnchorFile) {
		return s.trustState(), nil
	}
	if !s.env.Runner.Available(t.UpdateCommand) {
		return s.trustState(), actions.Failed(fmt.Sprintf("%s is not installed on this server.", t.UpdateCommand), "")
	}
	prior, _ := s.env.Writer.Snapshot(t.AnchorFile)
	if ca, _, _, err := s.loadCA(); err == nil && !s.ownsAnchor(prior.Data, ca) {
		return s.trustState(), actions.Conflict("The certificate at " + t.AnchorFile + " is not one NimVor installed, so NimVor leaves it alone.")
	}
	if _, err := s.env.Writer.Remove(t.AnchorFile); err != nil {
		return s.trustState(), actions.Failed("The CA file could not be removed from the trust store.", err.Error())
	}
	if out, err := s.env.Runner.Run(ctx, t.UpdateCommand, t.RemoveArgs...); err != nil {
		s.env.Writer.Restore(t.AnchorFile, prior)
		return s.trustState(), actions.Failed("The system trust store could not be updated. The CA was left in place.", string(out)+" "+err.Error())
	}
	return s.trustState(), nil
}

// Manual describes how to trust the CA where the system store does not reach.
type Manual struct {
	Target string   `json:"target"`
	Steps  []string `json:"steps"`
}

// ManualSteps are the instructions shown next to the CA. They are written so
// they stay correct without knowing the browser's version.
func ManualSteps() []Manual {
	const f = "nimvor-local-ca.crt"
	return []Manual{
		{"This server's command-line tools (curl, wget, git, Python, Go)", []string{"Use \"Trust on this server\". They read the system trust store."}},
		{"Firefox", []string{"Download " + f + " from this page.", "Open Settings → Privacy & Security → View Certificates → Authorities → Import.", "Choose the file and tick \"Trust this CA to identify websites\"."}},
		{"Chrome, Chromium, Edge on Linux", []string{"These browsers use their own certificate database, not the system store.", "Download " + f + ", then Settings → Privacy and security → Security → Manage certificates → Authorities → Import.", "Or from a terminal: certutil -d sql:$HOME/.pki/nssdb -A -t \"C,,\" -n \"NimVor Local CA\" -i " + f + " (certutil is in the libnss3-tools or nss-tools package)."}},
		{"Windows", []string{"Download " + f + ", double-click it and choose Install Certificate.", "Choose Local Machine and place it in \"Trusted Root Certification Authorities\"."}},
		{"macOS", []string{"Download " + f + " and open it: Keychain Access adds it.", "Open the certificate, expand Trust and set \"When using this certificate\" to Always Trust."}},
		{"Android", []string{"Download " + f + ", then Settings → Security → Encryption & credentials → Install a certificate → CA certificate.", "Many apps ignore certificates you install yourself; Chrome on Android uses them."}},
		{"iPhone and iPad", []string{"Open " + f + " in Safari and allow the profile, then install it in Settings → Profile Downloaded.", "Then Settings → General → About → Certificate Trust Settings and switch on full trust for NimVor Local CA."}},
	}
}
