package containers

import (
	"bufio"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"reflect"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/agentfs"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// Compose applications ("projects"): a folder /var/lib/nimvor-containers/compose/<name>/ with the application's
// compose.yaml and .env (both readable by root only) and a generated nimvor-override.yaml that labels every service as
// NimVor's. Only Docker Compose is supported: Podman has no built-in compose command.

const keepMarker = "*****"

var envKeyRe = regexp.MustCompile(`^[A-Za-z_][A-Za-z0-9_]{0,127}$`)

// ComposeRequest is a project's files.
type ComposeRequest struct {
	Name        string `json:"name"`
	YAML        string `json:"yaml"`
	Env         string `json:"env"`
	Owner       string `json:"owner"`
	AllowPublic bool   `json:"allow_public"`
	// Tenant, with Owner, makes this a hosting account's application (see tenant.go).
	Tenant *TenantLimits `json:"tenant,omitempty"`
}

// ComposeService is one service's state.
type ComposeService struct {
	Name   string   `json:"name"`
	State  string   `json:"state"`
	Health string   `json:"health"`
	Exit   int      `json:"exit_code"`
	Image  string   `json:"image"`
	Ports  []string `json:"ports"`
}

func composeEngine(ctx context.Context, env *host.Env) (Engine, error) {
	e, _ := Lookup(Docker)
	if err := ready(ctx, env, e); err != nil {
		return e, err
	}
	if out, err := env.Runner.Run(ctx, Docker, "compose", "version", "--short"); err != nil || strings.TrimSpace(string(out)) == "" {
		return e, actions.Failed("Docker Compose is not installed. Compose applications need Docker with its compose plugin; Podman is not supported for them yet.", "")
	}
	return e, nil
}

func projectOK(name string) error {
	if !projectRe.MatchString(name) {
		return invalid("The application name may use lower-case letters, digits, dashes and underscores (40 characters at most).")
	}
	return nil
}

func projectDir(name string) string { return filepath.Join(execx.ComposeDir, name) }

func (r ComposeRequest) limits() error {
	if len(r.YAML) == 0 || len(r.YAML) > 256*1024 {
		return invalid("The compose file is empty or longer than 256 KB.")
	}
	if strings.ContainsRune(r.YAML, 0) || strings.ContainsRune(r.Env, 0) || len(r.Env) > 64*1024 {
		return invalid("The files contain characters that are not allowed, or the environment is longer than 64 KB.")
	}
	return nil
}

// composeArgs builds a compose command line of the shapes execx accepts.
func composeArgs(project string, staging, override bool, verb ...string) []string {
	dir := projectDir(project)
	if staging {
		dir = filepath.Join(dir, "staging")
	}
	a := []string{"compose", "-p", project, "-f", filepath.Join(dir, "compose.yaml")}
	if override {
		a = append(a, "-f", filepath.Join(dir, "nimvor-override.yaml"))
	}
	a = append(a, "--project-directory", dir)
	return append(a, verb...)
}

func realPath(env *host.Env, p string) string {
	r, err := env.Root.Path(p)
	if err != nil {
		return ""
	}
	return r
}

func readProjectFile(env *host.Env, project, file string) (string, bool) {
	b, err := os.ReadFile(realPath(env, filepath.Join(projectDir(project), file)))
	return string(b), err == nil
}

// mergeEnv turns the text the person edited into the .env content: a line NAME=***** keeps the stored value.
func mergeEnv(text, stored string) (string, []string, error) {
	old := map[string]string{}
	for _, l := range strings.Split(stored, "\n") {
		if k, v, ok := strings.Cut(l, "="); ok {
			old[strings.TrimSpace(k)] = v
		}
	}
	var out strings.Builder
	var names []string
	seen := map[string]bool{}
	for i, l := range strings.Split(strings.ReplaceAll(text, "\r\n", "\n"), "\n") {
		l = strings.TrimSpace(l)
		if l == "" || strings.HasPrefix(l, "#") {
			continue
		}
		k, v, ok := strings.Cut(l, "=")
		k = strings.TrimSpace(k)
		if !ok || !envKeyRe.MatchString(k) {
			return "", nil, invalid("Environment line %d is not NAME=value.", i+1)
		}
		if seen[k] {
			return "", nil, invalid("The variable %s is set twice.", k)
		}
		seen[k] = true
		if v == keepMarker {
			ov, found := old[k]
			if !found {
				return "", nil, invalid("%s has no stored value to keep: type its value.", k)
			}
			v = ov
		}
		if strings.ContainsAny(v, "\n\r\x00") {
			return "", nil, invalid("The value of %s cannot contain line breaks.", k)
		}
		out.WriteString(k + "=" + v + "\n")
		names = append(names, k)
	}
	return out.String(), names, nil
}

func envNames(stored string) []string {
	var n []string
	for _, l := range strings.Split(stored, "\n") {
		if k, _, ok := strings.Cut(l, "="); ok && envKeyRe.MatchString(strings.TrimSpace(k)) {
			n = append(n, strings.TrimSpace(k))
		}
	}
	sort.Strings(n)
	return n
}

func writePrivate(env *host.Env, p string, data []byte) error {
	_, err := env.Writer.WriteFile(p, data, 0o600, agentfs.RootOwner)
	return err
}

// validateCompose has Docker Compose read the files in a staging folder and checks the result. Nothing live changes.
func validateCompose(ctx context.Context, env *host.Env, e Engine, r ComposeRequest, envContent string) (ComposeCheck, map[string]any, error) {
	res := ComposeCheck{Errors: []string{}, Warnings: []string{}, Services: []string{}, Ports: []string{}}
	if errs := checkComposeText(r.YAML); len(errs) > 0 {
		res.Errors = errs
		return res, nil, nil
	}
	stage := filepath.Join(projectDir(r.Name), "staging")
	if _, err := env.Writer.MkdirAll(stage, 0o700, agentfs.RootOwner); err != nil {
		return res, nil, actions.Failed("Could not prepare the check.", err.Error())
	}
	defer os.RemoveAll(realPath(env, stage))
	if err := writePrivate(env, filepath.Join(stage, "compose.yaml"), []byte(r.YAML)); err != nil {
		return res, nil, actions.Failed("Could not write the file to check.", err.Error())
	}
	if err := writePrivate(env, filepath.Join(stage, ".env"), []byte(envContent)); err != nil {
		return res, nil, actions.Failed("Could not write the environment to check.", err.Error())
	}
	cctx, cancel := context.WithTimeout(ctx, 60*time.Second)
	defer cancel()
	out, err := env.Runner.Run(cctx, e.ID, composeArgs(r.Name, true, false, "config", "--format", "json", "--no-env-resolution")...)
	if err != nil {
		res.Errors = []string{composeMessage(host.Output(out), err)}
		return res, nil, nil
	}
	var cfg map[string]any
	if json.Unmarshal(out, &cfg) != nil {
		res.Errors = []string{"Docker Compose's answer was not understood."}
		return res, nil, nil
	}
	if n, _ := cfg["name"].(string); n != "" && n != r.Name {
		res.Errors = []string{fmt.Sprintf("The file sets the project name %q; remove the name: line (the application is called %s).", n, r.Name)}
		return res, nil, nil
	}
	delete(cfg, "name")
	res = checkCompose(cfg, r.Name, r.AllowPublic)
	res.Errors = append(res.Errors, portClashes(ctx, env, e, r.Name, cfg)...)
	for _, n := range res.ExternalNetwork {
		if nw, err := oneNetwork(ctx, env, e, n); err != nil || !nw.Managed {
			res.Errors = append(res.Errors, fmt.Sprintf("The network %q is declared external but was not created by NimVor, so it cannot be used.", n))
		}
	}
	for _, v := range res.ExternalVolume {
		if _, err := managedVolume(ctx, env, e, v); err != nil {
			res.Errors = append(res.Errors, fmt.Sprintf("The volume %q is declared external but was not created by NimVor, so it cannot be used.", v))
		}
	}
	return res, cfg, nil
}

// composeMessage keeps what helps the person (Compose's own explanation) and drops paths of the server.
const composeTooOld = "This server's Docker Compose is too old for NimVor to check a file safely, so Compose applications cannot be deployed here. Install a newer Docker Compose plugin."

func composeMessage(out string, err error) string {
	m := strings.TrimSpace(out)
	if m == "" {
		m = err.Error()
	}
	// The option keeps Compose from reading env_file paths before NimVor has checked them, so there is no fallback
	// without it (Debian 13's Compose 2.26 does not have it).
	if strings.Contains(m, "unknown flag: --no-env-resolution") {
		return composeTooOld
	}
	m = strings.ReplaceAll(m, execx.ComposeDir+"/", "")
	if len(m) > 600 {
		m = m[:600] + "…"
	}
	return "Docker Compose could not read the file: " + m
}

// ValidateCompose is the read-only check.
func ValidateCompose(ctx context.Context, env *host.Env, r ComposeRequest) (ComposeCheck, error) {
	if err := projectOK(r.Name); err != nil {
		return ComposeCheck{}, err
	}
	if err := r.limits(); err != nil {
		return ComposeCheck{}, err
	}
	e, err := composeEngine(ctx, env)
	if err != nil {
		return ComposeCheck{}, err
	}
	stored, _ := readProjectFile(env, r.Name, ".env")
	content, _, err := mergeEnv(r.Env, stored)
	if err != nil {
		return ComposeCheck{}, err
	}
	res, _, err := validateCompose(ctx, env, e, r, content)
	return res, err
}

func psServices(ctx context.Context, env *host.Env, e Engine, project string, override bool) ([]ComposeService, error) {
	out, err := env.Runner.Run(ctx, e.ID, composeArgs(project, false, override, "ps", "--all", "--format", "json")...)
	if err != nil && len(out) == 0 {
		return nil, friendly("Could not read the application's services.", host.Output(out), err)
	}
	var rows []map[string]any
	txt := strings.TrimSpace(string(out))
	if strings.HasPrefix(txt, "[") {
		json.Unmarshal([]byte(txt), &rows)
	} else {
		for _, l := range lines(out) {
			var m map[string]any
			if json.Unmarshal([]byte(l), &m) == nil {
				rows = append(rows, m)
			}
		}
	}
	list := []ComposeService{}
	for _, m := range rows {
		s := ComposeService{Name: str(m["Service"]), State: str(m["State"]), Health: str(m["Health"]), Image: str(m["Image"]), Ports: []string{}}
		if f, ok := m["ExitCode"].(float64); ok {
			s.Exit = int(f)
		}
		for _, p := range asList(m["Publishers"]) {
			pm := asMap(p)
			if pub, ok := pm["PublishedPort"].(float64); ok && pub > 0 {
				s.Ports = append(s.Ports, fmt.Sprintf("%s:%d → %v/%s", ifEmpty(str(pm["URL"]), "0.0.0.0"), int(pub), pm["TargetPort"], str(pm["Protocol"])))
			}
		}
		list = append(list, s)
	}
	sort.Slice(list, func(a, b int) bool { return list[a].Name < list[b].Name })
	return list, nil
}

func writeOverride(env *host.Env, project, owner string, services []string, tenant *tenantMarker) error {
	labels := map[string]string{"nimvor.managed": "true", "nimvor.compose": project}
	if owner != "" {
		labels["nimvor.owner"] = owner
	}
	svc := map[string]any{}
	for _, s := range services {
		cfg := map[string]any{}
		if tenant != nil {
			cfg = tenantService(tenant.Limits)
		}
		cfg["labels"] = labels
		svc[s] = cfg
	}
	b, _ := json.MarshalIndent(map[string]any{"services": svc}, "", "  ")
	return writePrivate(env, filepath.Join(projectDir(project), "nimvor-override.yaml"), b)
}

// DeployCompose validates, writes and starts an application (a job). A first deployment that fails is stopped; an update
// that fails goes back to the previous files and is started again.
func DeployCompose(ctx context.Context, env *host.Env, r ComposeRequest, log io.Writer) (any, error) {
	e, err := composeEngine(ctx, env)
	if err != nil {
		return nil, err
	}
	marker, err := readTenant(env, r.Name)
	if err != nil {
		return nil, err
	}
	// Deploying starts an application, so a suspended one is refused however the request is made.
	if marker != nil && marker.Suspended {
		return nil, actions.Conflict("The application is suspended.")
	}
	stored, existed := readProjectFile(env, r.Name, ".env")
	if r.Tenant != nil {
		if r.Owner == "" {
			return nil, invalid("A tenant application needs its owner.")
		}
		if err := r.Tenant.check(); err != nil {
			return nil, err
		}
		if _, had := readProjectFile(env, r.Name, "compose.yaml"); marker == nil && had {
			return nil, actions.Conflict("An application named " + r.Name + " already exists.")
		}
		if marker != nil && marker.Owner != r.Owner {
			return nil, actions.Conflict("An application named " + r.Name + " already exists.")
		}
	}
	content, names, err := mergeEnv(r.Env, stored)
	if err != nil {
		return nil, err
	}
	fmt.Fprintf(log, "Checking the file\n")
	check, cfg, err := validateCompose(ctx, env, e, r, content)
	if err != nil {
		return nil, err
	}
	if len(check.Errors) > 0 {
		return nil, actions.Failed("The compose file was not deployed: "+strings.Join(check.Errors, " "), "")
	}
	// A tenant application stays one whoever edits it; its owner does not change.
	var next *tenantMarker
	if marker != nil {
		m := *marker
		next, r.Owner = &m, marker.Owner
	}
	if r.Tenant != nil {
		if next == nil {
			next = &tenantMarker{Owner: r.Owner}
		}
		next.Limits = *r.Tenant
	}
	if next != nil {
		ports := checkTenant(cfg, &check)
		if len(check.Errors) > 0 {
			return nil, actions.Failed("The compose file was not deployed: "+strings.Join(check.Errors, " "), "")
		}
		next.Ports = ports
		// Held until the record is written, so two deployments cannot take the same port.
		portMu.Lock()
		defer portMu.Unlock()
		if p := portTaken(env, r.Name, ports); p != 0 {
			return nil, actions.Conflict(fmt.Sprintf("Port %d belongs to another application.", p))
		}
	}
	dir := projectDir(r.Name)
	oldYAML, hadYAML := readProjectFile(env, r.Name, "compose.yaml")
	_ = existed
	if _, err := env.Writer.MkdirAll(dir, 0o700, agentfs.RootOwner); err != nil {
		return nil, actions.Failed("Could not prepare the application's folder.", err.Error())
	}
	if hadYAML {
		writePrivate(env, filepath.Join(dir, "compose.yaml.prev"), []byte(oldYAML))
		writePrivate(env, filepath.Join(dir, "env.prev"), []byte(stored))
	}
	if err := writePrivate(env, filepath.Join(dir, "compose.yaml"), []byte(r.YAML)); err != nil {
		return nil, actions.Failed("Could not write the compose file.", err.Error())
	}
	if err := writePrivate(env, filepath.Join(dir, ".env"), []byte(content)); err != nil {
		return nil, actions.Failed("Could not write the environment.", err.Error())
	}
	if err := writeOverride(env, r.Name, r.Owner, check.Services, next); err != nil {
		return nil, actions.Failed("Could not write the labels file.", err.Error())
	}
	if next != nil {
		if err := writeTenant(env, r.Name, *next); err != nil {
			return nil, actions.Failed("Could not record who owns the application.", err.Error())
		}
		// The ports are closed to other accounts before anything listens on them.
		if err := applyGuard(ctx, env); err != nil {
			return nil, err
		}
	}
	run := func(verb ...string) ([]byte, error) {
		return env.Runner.RunWith(ctx, e.ID, execx.Opts{Output: log, Timeout: -1}, composeArgs(r.Name, false, true, verb...)...)
	}
	fmt.Fprintf(log, "Starting the application (images are downloaded if needed)\n")
	_, upErr := run("up", "-d", "--remove-orphans")
	var verifyErr error
	if upErr == nil {
		verifyErr = waitRunning(ctx, env, e, r.Name, check.Services)
	}
	if upErr != nil || verifyErr != nil {
		cause := upErr
		if cause == nil {
			cause = verifyErr
		}
		fmt.Fprintf(log, "It did not come up: %v\n", cause)
		if marker != nil {
			// The previous version's ports and limits come back with its files.
			if err := writeTenant(env, r.Name, *marker); err == nil {
				_ = applyGuard(context.Background(), env)
			}
		}
		return nil, rollbackCompose(ctx, env, e, r, hadYAML, oldYAML, stored, marker, cause, log)
	}
	svcs, _ := psServices(ctx, env, e, r.Name, true)
	return map[string]any{"services": svcs, "env_names": names}, nil
}

// waitRunning watches the application's containers for a while: every service has to be up, and no container may
// restart, die or be replaced while it is watched (a service that crashes and is restarted by its restart policy
// looks "running" at any single moment).
func waitRunning(ctx context.Context, env *host.Env, e Engine, project string, want []string) error {
	type seen struct {
		restarts int
		started  string
	}
	var prev map[string]seen
	stable := 0
	problem := "nothing was seen running"
	for i := 0; i < 12; i++ {
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(settleDelay):
		}
		problem = ""
		svcs, _ := psServices(ctx, env, e, project, true)
		have := map[string]bool{}
		for _, s := range svcs {
			have[s.Name] = true
			if s.State == "restarting" || (s.State != "running" && !(s.State == "exited" && s.Exit == 0)) {
				problem = fmt.Sprintf("%s is %s (exit code %d)", s.Name, s.State, s.Exit)
			}
		}
		for _, w := range want {
			if !have[w] {
				problem = "the service " + w + " has no container"
			}
		}
		out, _ := env.Runner.Run(ctx, e.ID, "ps", "-a", "--filter", "label=nimvor.compose="+project, "--format", "{{.Names}}")
		var names []string
		for _, n := range lines(out) {
			if nameRe.MatchString(n) {
				names = append(names, n)
			}
		}
		cs, _ := inspectMany(ctx, env, e, names)
		now := map[string]seen{}
		for _, c := range cs {
			now[c.Name] = seen{c.RestartCount, c.StartedAt}
			if c.State == "restarting" || (!c.Running && c.ExitCode != 0) || (!c.Running && c.State != "exited") {
				problem = fmt.Sprintf("%s is %s (exit code %d)", c.Name, c.State, c.ExitCode)
			}
		}
		if problem == "" && prev != nil && !reflect.DeepEqual(prev, now) {
			problem = "a container restarted while the application was watched"
		}
		if problem == "" {
			stable++
			if stable >= 4 {
				return nil
			}
		} else {
			stable = 0
		}
		prev = now
	}
	return fmt.Errorf("%s", problem)
}

func rollbackCompose(ctx context.Context, env *host.Env, e Engine, r ComposeRequest, had bool, oldYAML, oldEnv string, tenant *tenantMarker, cause error, log io.Writer) error {
	bg := context.Background()
	dir := projectDir(r.Name)
	tail := ""
	if out, err := env.Runner.Run(bg, e.ID, composeArgs(r.Name, false, true, "logs", "--no-color", "--timestamps", "--tail", "15")...); err == nil {
		tail = strings.TrimSpace(string(out))
	}
	if !had {
		fmt.Fprintf(log, "Stopping the new application\n")
		env.Runner.Run(bg, e.ID, composeArgs(r.Name, false, true, "down", "--remove-orphans")...)
		return actions.Failed("The application did not start and was stopped. Its files were kept so you can fix and deploy again. "+cause.Error(), tail)
	}
	fmt.Fprintf(log, "Going back to the previous files\n")
	writePrivate(env, filepath.Join(dir, "compose.yaml"), []byte(oldYAML))
	writePrivate(env, filepath.Join(dir, ".env"), []byte(oldEnv))
	// The labels file lists the previous services too; Compose ignores services it does not know.
	if prev, _, err := validateCompose(bg, env, e, ComposeRequest{Name: r.Name, YAML: oldYAML, Owner: r.Owner, AllowPublic: true}, oldEnv); err == nil && len(prev.Services) > 0 {
		writeOverride(env, r.Name, r.Owner, prev.Services, tenant)
	}
	if out, err := env.Runner.RunWith(bg, e.ID, execx.Opts{Output: log, Timeout: -1}, composeArgs(r.Name, false, true, "up", "-d", "--remove-orphans")...); err != nil {
		return actions.Failed("The update failed and the previous version could not be started again. Look at the application's services.", shorten(host.Output(out), err)+" | "+cause.Error())
	}
	return actions.Failed("The update was not applied and the previous version is running again. "+cause.Error(), tail)
}

// ComposeInfo is one application.
type ComposeInfo struct {
	Name     string           `json:"name"`
	Services []ComposeService `json:"services"`
	Running  int              `json:"running"`
	Total    int              `json:"total"`
	YAML     string           `json:"yaml,omitempty"`
	EnvNames []string         `json:"env_names"`
	Owner    string           `json:"owner"`
	// Tenant applications only.
	Suspended bool `json:"suspended"`
}

func composeInfo(ctx context.Context, env *host.Env, e Engine, name string, full bool) (ComposeInfo, error) {
	yaml, ok := readProjectFile(env, name, "compose.yaml")
	if !ok {
		return ComposeInfo{}, actions.NotFound("There is no application named " + name + ".")
	}
	stored, _ := readProjectFile(env, name, ".env")
	info := ComposeInfo{Name: name, EnvNames: envNames(stored), Services: []ComposeService{}}
	if m, err := readTenant(env, name); err == nil && m != nil {
		info.Owner, info.Suspended = m.Owner, m.Suspended
	}
	if full {
		info.YAML = yaml
	}
	if svcs, err := psServices(ctx, env, e, name, true); err == nil {
		info.Services = svcs
	}
	for _, s := range info.Services {
		info.Total++
		if s.State == "running" {
			info.Running++
		}
	}
	return info, nil
}

// ListCompose returns the applications NimVor knows.
func ListCompose(ctx context.Context, env *host.Env) ([]ComposeInfo, error) {
	e, err := composeEngine(ctx, env)
	if err != nil {
		return nil, err
	}
	entries, _ := os.ReadDir(realPath(env, execx.ComposeDir))
	out := []ComposeInfo{}
	for _, d := range entries {
		if !d.IsDir() || !projectRe.MatchString(d.Name()) {
			continue
		}
		if info, err := composeInfo(ctx, env, e, d.Name(), false); err == nil {
			out = append(out, info)
		}
	}
	return out, nil
}

// ControlCompose starts, stops, restarts or updates an application.
func ControlCompose(ctx context.Context, env *host.Env, name, verb, tenant string, log io.Writer) (any, error) {
	if err := projectOK(name); err != nil {
		return nil, err
	}
	m, err := ownedBy(env, name, tenant)
	if err != nil {
		return nil, err
	}
	if m != nil && verb != "stop" {
		if m.Suspended {
			return nil, actions.Conflict("The application is suspended.")
		}
		if err := applyGuard(ctx, env); err != nil {
			return nil, err
		}
	}
	e, err := composeEngine(ctx, env)
	if err != nil {
		return nil, err
	}
	if _, ok := readProjectFile(env, name, "compose.yaml"); !ok {
		return nil, actions.NotFound("There is no application named " + name + ".")
	}
	run := func(v ...string) error {
		out, err := env.Runner.RunWith(ctx, e.ID, execx.Opts{Output: log, Timeout: -1}, composeArgs(name, false, true, v...)...)
		if err != nil {
			return friendly("The action failed.", host.Output(out), err)
		}
		return nil
	}
	switch verb {
	case "start", "stop", "restart":
		if err := run(verb); err != nil {
			return nil, err
		}
	case "update":
		// Newer images of the same tags, then only what changed is recreated.
		if err := run("pull"); err != nil {
			return nil, err
		}
		if err := run("up", "-d", "--remove-orphans"); err != nil {
			return nil, err
		}
	default:
		return nil, invalid("That is not an action for an application.")
	}
	return composeInfo(ctx, env, e, name, false)
}

// RemoveCompose stops and removes an application's containers and networks and deletes its files. Its volumes are kept
// unless volumes is set.
func RemoveCompose(ctx context.Context, env *host.Env, name string, volumes bool, tenant string, log io.Writer) (any, error) {
	if err := projectOK(name); err != nil {
		return nil, err
	}
	m, err := ownedBy(env, name, tenant)
	if err != nil {
		return nil, err
	}
	e, err := composeEngine(ctx, env)
	if err != nil {
		return nil, err
	}
	if _, ok := readProjectFile(env, name, "compose.yaml"); !ok {
		return nil, actions.NotFound("There is no application named " + name + ".")
	}
	verb := []string{"down", "--remove-orphans"}
	if volumes {
		verb = append(verb, "--volumes")
	}
	if out, err := env.Runner.RunWith(ctx, e.ID, execx.Opts{Output: log, Timeout: -1}, composeArgs(name, false, true, verb...)...); err != nil {
		return nil, friendly("The application could not be removed.", host.Output(out), err)
	}
	os.RemoveAll(realPath(env, projectDir(name)))
	// The backups of a hosting account's application hold its data: they go when the data goes.
	if m != nil && volumes {
		os.RemoveAll(appBackupDir(env, name))
	}
	if m != nil {
		if err := applyGuard(ctx, env); err != nil {
			fmt.Fprintf(log, "The port rules could not be updated: %v\n", err)
		}
	}
	return map[string]any{"removed": name, "volumes_removed": volumes}, nil
}

// ComposeLogs returns the last lines of the application's output.
func ComposeLogs(ctx context.Context, env *host.Env, name, service string, tail int, since string) (any, error) {
	if err := projectOK(name); err != nil {
		return nil, err
	}
	if service != "" && !serviceRe.MatchString(service) {
		return nil, invalid("That is not a service name.")
	}
	if tail <= 0 || tail > 2000 {
		tail = 200
	}
	e, err := composeEngine(ctx, env)
	if err != nil {
		return nil, err
	}
	args := composeArgs(name, false, true, "logs", "--no-color", "--timestamps", "--tail", fmt.Sprint(tail))
	if since != "" {
		if !sinceRe.MatchString(since) {
			return nil, invalid("Use a period such as 10m or a time as the log shows it.")
		}
		args = append(args, "--since", since)
	}
	if service != "" {
		args = append(args, service)
	}
	out, err := env.Runner.Run(ctx, e.ID, args...)
	if err != nil && len(out) == 0 {
		return nil, friendly("Could not read the log.", "", err)
	}
	sc := bufio.NewScanner(strings.NewReader(string(out)))
	_ = sc
	return map[string]any{"name": name, "service": service, "log": string(out)}, nil
}

var heldPortRe = regexp.MustCompile(`:([0-9]+) →`)

// portClashes names the host ports a file publishes that something else on this server already listens on. The ports the
// application itself holds right now are free to be kept.
func portClashes(ctx context.Context, env *host.Env, e Engine, project string, cfg map[string]any) []string {
	held := map[int]bool{}
	if svcs, err := psServices(ctx, env, e, project, true); err == nil {
		for _, s := range svcs {
			for _, p := range s.Ports {
				if m := heldPortRe.FindStringSubmatch(p); m != nil {
					n, _ := strconv.Atoi(m[1])
					held[n] = true
				}
			}
		}
	}
	var out []string
	seen := map[int]bool{}
	for _, name := range sortedKeys(asMap(cfg["services"])) {
		for _, pv := range asList(asMap(asMap(cfg["services"])[name])["ports"]) {
			p := asMap(pv)
			n, err := strconv.Atoi(fmt.Sprintf("%v", p["published"]))
			if err != nil || n < 1 || n > 65535 || str(p["protocol"]) == "udp" {
				continue
			}
			if seen[n] {
				out = append(out, fmt.Sprintf("Port %d is published twice.", n))
				continue
			}
			seen[n] = true
			if !held[n] {
				ip := ifEmpty(str(p["host_ip"]), "0.0.0.0")
				if err := portFree(PortMap{HostIP: ip, HostPort: n, Proto: "tcp"}); err != nil {
					out = append(out, fmt.Sprintf("Port %d is already in use on this server. Choose another.", n))
				}
			}
		}
	}
	return out
}

// FreePorts returns ports on 127.0.0.1 nothing listens on and that are not in skip, from a range NimVor keeps for its
// containers.
func FreePorts(count int, skip ...int) []int {
	taken := map[int]bool{}
	for _, p := range skip {
		taken[p] = true
	}
	if count < 1 {
		count = 1
	}
	if count > 10 {
		count = 10
	}
	var out []int
	for p := 20000; p < 30000 && len(out) < count; p++ {
		if !taken[p] && portFree(PortMap{HostIP: "127.0.0.1", HostPort: p, Proto: "tcp"}) == nil {
			out = append(out, p)
		}
	}
	return out
}
