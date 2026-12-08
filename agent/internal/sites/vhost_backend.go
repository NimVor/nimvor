package sites

import (
	"path/filepath"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/changeset"
	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/http3conf"
	"github.com/NimVor/nimvor/agent/internal/modsec"
	"github.com/NimVor/nimvor/agent/internal/tlsprofile"
	"github.com/NimVor/nimvor/agent/internal/webprotect"
	"github.com/NimVor/nimvor/agent/internal/webserver"
)

// vhostBackend writes and removes a website's virtual host for the active web engine. Only what differs between engines
// is here (the file's syntax and place, and the files only that engine needs); the rest of a website's lifecycle (account,
// folders, PHP-FPM pool, validation, reload, rollback) is the same for every engine.
type vhostBackend interface {
	// id is the engine's short name.
	id() string
	// dirs are the folders the virtual host files live in, created when missing.
	dirs() []string
	// file and link are the website's virtual host file and the entry that enables it.
	file(s Spec) (file, link string)
	// write adds the website's virtual host, and what only this engine needs for it, to the change set.
	write(cfg *changeset.Set, s Spec, l Layout)
	// remove adds the removal of the website's virtual host files for domain.
	remove(set *changeset.Set, domain string)
}

// backend returns the virtual host backend of the active web engine.
func (m *Manager) backend() vhostBackend {
	if m.Env.Engine().ID() == "apache" {
		return apacheBackend{m}
	}
	return nginxBackend{m}
}

type nginxBackend struct{ m *Manager }

func (nginxBackend) id() string { return "nginx" }

func (b nginxBackend) dirs() []string { return []string{b.m.Env.M.NginxAvailable} }

func (b nginxBackend) file(s Spec) (string, string) {
	name := "nimvor-" + s.Domain + ".conf"
	return filepath.Join(b.m.Env.M.NginxAvailable, name), filepath.Join(b.m.Env.M.NginxEnabled, name)
}

func (b nginxBackend) write(cfg *changeset.Set, s Spec, l Layout) {
	e := b.m.Env
	cfg.Write(filepath.Join(e.M.NginxEnabled, "nimvor-00-proxy-map.conf"), []byte(RenderProxyMap()), 0o644, agentfs.RootOwner)
	if s.Cache != nil {
		cfg.Write(filepath.Join(e.M.NginxEnabled, "nimvor-00-cache-flags.conf"), []byte(RenderCacheFlags()), 0o644, agentfs.RootOwner)
	}
	if s.HTTPS {
		tlsprofile.Ensure(e, cfg)
		http3conf.Ensure(e, cfg)
	}
	cfg.Write(l.NginxFile, []byte(RenderNginx(s, l)), ConfigMode, agentfs.RootOwner)
	if s.Enabled {
		cfg.Link(l.NginxFile, l.NginxLink)
	} else {
		cfg.Remove(l.NginxLink)
	}
}

func (b nginxBackend) remove(set *changeset.Set, domain string) {
	name := "nimvor-" + domain + ".conf"
	set.Remove(filepath.Join(b.m.Env.M.NginxEnabled, name))
	set.Remove(filepath.Join(b.m.Env.M.NginxAvailable, name))
}

type apacheBackend struct{ m *Manager }

func (apacheBackend) id() string { return "apache" }

func (b apacheBackend) dirs() []string {
	return []string{webserver.LiveDir, webserver.LiveDir + "/sites"}
}

// file is the website's virtual host in the live Apache instance; there is no separate "enabled" entry: a website that is
// enabled has its file, and a disabled one has none.
func (b apacheBackend) file(s Spec) (string, string) {
	return filepath.Join(webserver.LiveDir, "sites", "nimvor-"+s.Domain+".conf"), ""
}

// write renders the website for Apache. The live instance loads its modules itself (see liveConf), so the file only holds the
// virtual hosts; a module that is not installed makes the instance's configuration test fail, and nothing is kept.
func (b apacheBackend) write(cfg *changeset.Set, s Spec, l Layout) {
	file, _ := b.file(s)
	if !s.Enabled {
		cfg.Remove(file)
		return
	}
	pv := RenderApache(s, b.m.withProtection(l, s.Domain))
	cfg.Write(file, []byte(pv.Conf), ConfigMode, agentfs.RootOwner)
}

func (b apacheBackend) remove(set *changeset.Set, domain string) {
	set.Remove(filepath.Join(webserver.LiveDir, "sites", "nimvor-"+domain+".conf"))
}

// apacheModuleLoads is the LoadModule block of a virtual host file: one guarded line per module that is on disk. Modules
// that are built into the program, or that the distribution loads itself, are skipped by their guard.
func apacheModuleLoads(e *host.Env, modules []string) string {
	dir := ""
	for _, d := range apacheModuleDirs() {
		if e.Root.IsDir(d) {
			dir = d
			break
		}
	}
	out := ""
	for _, mod := range modules {
		// Built in (or already required by Apache itself): nothing to load.
		if mod == "mpm_event" || dir == "" {
			continue
		}
		so := filepath.Join(dir, "mod_"+mod+".so")
		if !e.Root.Exists(so) {
			continue
		}
		out += "<IfModule !" + mod + "_module>\n    LoadModule " + mod + "_module " + so + "\n</IfModule>\n"
	}
	if out != "" {
		out = "# Modules this website needs, loaded only when Apache does not have them yet.\n" + out + "\n"
	}
	return out
}

// withProtection fills the Layout's Apache protection fields from the website's saved protection.
func (m *Manager) withProtection(l Layout, domain string) Layout {
	p := webprotect.Apache(m.Env, domain)
	l.ApacheProtect, l.ApacheProtectModules, l.ApacheProtectFindings = p.Conf, p.Modules, p.Findings
	// Traffic limits and country restrictions run as ModSecurity rules (see webprotect.ApacheLimits and ApacheCountries).
	limitRules, nLimits, lf := webprotect.ApacheLimits(m.Env, domain)
	countryRules, files, cf := webprotect.ApacheCountries(m.Env, domain, l.ApacheDir)
	l.ApacheProtectFindings = append(l.ApacheProtectFindings, lf...)
	l.ApacheProtectFindings = append(l.ApacheProtectFindings, cf...)
	rules := limitRules + countryRules
	var features []string
	if nLimits > 0 {
		features = append(features, "Traffic limits")
	}
	if countryRules != "" {
		features = append(features, "Country restriction")
	}
	lose := func(why string) {
		for _, f := range features {
			l.ApacheProtectFindings = append(l.ApacheProtectFindings, webserver.Finding{Feature: f, Level: "unsupported", Message: why})
		}
	}
	if modsec.ModuleInstalled(m.Env) {
		site := ""
		if l.ModSecActive {
			site = modsec.ApacheSite(m.Env, domain)
		}
		switch {
		case len(features) > 0 && strings.Contains(site, "DetectionOnly"):
			// The engine only watches on this website, so these rules could not refuse anything.
			lose("ModSecurity only detects on this website, and this runs in the same engine, so it could not refuse anything. Turn ModSecurity to blocking or off, or keep this website on Nginx.")
			l.ApacheModSec = site
		case len(features) > 0 && site == "":
			l.ApacheModSec, l.ApacheFiles = modsec.LimitsOnly+rules, files
		default:
			l.ApacheModSec, l.ApacheFiles = site+rules, files
		}
	} else if len(features) > 0 {
		lose("This runs as ModSecurity rules on Apache and Apache's ModSecurity module (libapache2-mod-security2, or mod_security) is not installed, so it would not apply.")
	}
	return l
}
