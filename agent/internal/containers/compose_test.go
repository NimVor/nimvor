package containers

import (
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
)

type composeFake struct {
	config    string // JSON answered to "config"
	configErr string
	ps        []map[string]any
	upErr     bool
	psAfterUp func() []map[string]any
	upCount   int
}

func composeFx(t *testing.T) (*fx, *composeFake, *volNetStore) {
	settleDelay = time.Millisecond
	f, d, s, v := volnetFx(t)
	_ = d
	_ = s
	cf := &composeFake{}
	base := f.h.Respond
	f.h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "docker" && strings.Join(args, " ") == "compose version --short" {
			return "2.29.7\n", nil, true
		}
		if id == "docker" && args[0] == "compose" && len(args) > 8 {
			verb := ""
			for i, a := range args {
				if a == "--project-directory" {
					verb = strings.Join(args[i+2:], " ")
				}
			}
			switch {
			case strings.HasPrefix(verb, "config"):
				if cf.configErr != "" {
					return cf.configErr, errors.New("exit 1"), true
				}
				return cf.config, nil, true
			case strings.HasPrefix(verb, "up"):
				cf.upCount++
				if cf.upErr {
					return "Error response from daemon: pull access denied for x", errors.New("exit 1"), true
				}
				if cf.psAfterUp != nil {
					cf.ps = cf.psAfterUp()
				}
				return "", nil, true
			case strings.HasPrefix(verb, "ps"):
				var out []string
				for _, m := range cf.ps {
					b, _ := json.Marshal(m)
					out = append(out, string(b))
				}
				return strings.Join(out, "\n"), nil, true
			case strings.HasPrefix(verb, "logs"):
				return "web-1  | 2026-09-01T12:00:00Z listening\n", nil, true
			default:
				return "", nil, true
			}
		}
		return base(id, args)
	}
	return f, cf, v
}

const simpleYAML = "services:\n  web:\n    image: nginx:1.27\n    restart: always\n    ports:\n      - \"127.0.0.1:8080:80\"\n"
const simpleConfig = `{"name":"shop","services":{"web":{"image":"nginx:1.27","restart":"always","ports":[{"host_ip":"127.0.0.1","target":80,"published":"8080","protocol":"tcp"}]}}}`

func running(names ...string) []map[string]any {
	var l []map[string]any
	for _, n := range names {
		l = append(l, map[string]any{"Service": n, "State": "running", "Image": "nginx:1.27", "ExitCode": 0})
	}
	return l
}

func (f *fx) composeJob(action string, in map[string]any) (map[string]any, error) {
	f.t.Helper()
	m, err := f.call(action, in)
	if err != nil {
		return nil, err
	}
	f.h.Env.Jobs.Drain()
	j, _ := f.h.Env.Jobs.Get(m["job_id"].(string))
	if j.Status != "succeeded" {
		return nil, errors.New(j.Error)
	}
	b, _ := json.Marshal(j.Result)
	var out map[string]any
	json.Unmarshal(b, &out)
	return out, nil
}

func (f *fx) projectFile(name string) string {
	return f.h.Read("var/lib/nimvor-containers/compose/shop/" + name)
}

func TestValidateReadsTheFileThroughComposeAndLeavesNothingBehind(t *testing.T) {
	f, cf, _ := composeFx(t)
	cf.config = simpleConfig
	m, err := f.call("compose.validate", map[string]any{"name": "shop", "yaml": simpleYAML, "env": "TOKEN=abc"})
	if err != nil {
		t.Fatal(err)
	}
	if len(m["errors"].([]any)) != 0 || m["services"].([]any)[0] != "web" {
		t.Fatalf("%v", m)
	}
	if f.h.Exists("/var/lib/nimvor-containers/compose/shop/staging") || f.h.Exists("/var/lib/nimvor-containers/compose/shop/compose.yaml") {
		t.Fatal("validation left files behind")
	}
	for _, c := range f.h.Runner.Calls {
		if strings.Contains(c, " up ") || strings.Contains(c, " down") {
			t.Fatalf("validation changed something: %s", c)
		}
	}
	// What Compose says is shown, without the server's folders.
	cf.configErr = "validating " + "/var/lib/nimvor-containers/compose/shop/staging/compose.yaml: services.web.ports must be a list"
	m, _ = f.call("compose.validate", map[string]any{"name": "shop", "yaml": simpleYAML})
	msg := m["errors"].([]any)[0].(string)
	if !strings.Contains(msg, "ports must be a list") || strings.Contains(msg, "/var/lib") {
		t.Fatalf("message: %s", msg)
	}
	// Compose's own project name is refused (the application has its name).
	cf.configErr = ""
	cf.config = `{"name":"other","services":{"web":{"image":"x:1"}}}`
	m, _ = f.call("compose.validate", map[string]any{"name": "shop", "yaml": "name: other\nservices: {}"})
	if !strings.Contains(m["errors"].([]any)[0].(string), "project name") {
		t.Fatalf("%v", m)
	}
}

func TestValidateRefusesIncludeBeforeComposeReadsAnything(t *testing.T) {
	f, cf, _ := composeFx(t)
	cf.config = simpleConfig
	m, err := f.call("compose.validate", map[string]any{"name": "shop", "yaml": "include:\n  - /etc/passwd\nservices: {}"})
	if err != nil {
		t.Fatal(err)
	}
	if len(m["errors"].([]any)) == 0 {
		t.Fatal("accepted")
	}
	for _, c := range f.h.Runner.Calls {
		if strings.Contains(c, " -p shop ") {
			t.Fatalf("compose read the file: %v", c)
		}
	}
}

func TestValidateRefusesBadNamesAndHugeFilesAndComposeIsNeeded(t *testing.T) {
	f, _, _ := composeFx(t)
	for _, name := range []string{"", "Shop", "-x", "a/b", "../x", strings.Repeat("a", 41)} {
		if _, err := f.call("compose.validate", map[string]any{"name": name, "yaml": simpleYAML}); err == nil {
			t.Errorf("%q accepted", name)
		}
	}
	if _, err := f.call("compose.validate", map[string]any{"name": "shop", "yaml": strings.Repeat("a", 300*1024)}); err == nil {
		t.Error("huge file accepted")
	}
	f.h.Runner.Unavailable["docker"] = true
	if _, err := f.call("compose.validate", map[string]any{"name": "shop", "yaml": simpleYAML}); err == nil {
		t.Error("validated without a runtime")
	}
}

func TestDeployWritesPrivateFilesLabelsEveryServiceAndStartsIt(t *testing.T) {
	f, cf, _ := composeFx(t)
	cf.config = simpleConfig
	cf.ps = running("web")
	res, err := f.composeJob("compose.deploy", map[string]any{"name": "shop", "yaml": simpleYAML, "env": "DB_PASSWORD=hunter2-secret", "owner": "7"})
	if err != nil {
		t.Fatal(err)
	}
	for _, n := range []string{"compose.yaml", ".env", "nimvor-override.yaml"} {
		fi, e := os.Stat(filepath.Join(f.h.Base, "var/lib/nimvor-containers/compose/shop", n))
		if e != nil || fi.Mode().Perm() != 0o600 {
			t.Fatalf("%s: %v %v", n, e, fi)
		}
	}
	if f.projectFile("compose.yaml") != simpleYAML || f.projectFile(".env") != "DB_PASSWORD=hunter2-secret\n" {
		t.Fatal("files differ")
	}
	var ov map[string]any
	json.Unmarshal([]byte(f.projectFile("nimvor-override.yaml")), &ov)
	labels := ov["services"].(map[string]any)["web"].(map[string]any)["labels"].(map[string]any)
	if labels["nimvor.managed"] != "true" || labels["nimvor.compose"] != "shop" || labels["nimvor.owner"] != "7" {
		t.Fatalf("labels: %v", labels)
	}
	if cf.upCount != 1 {
		t.Fatalf("up ran %d times", cf.upCount)
	}
	b, _ := json.Marshal(res)
	if strings.Contains(string(b), "hunter2") {
		t.Fatal("secret in the result")
	}
	if names := res["env_names"].([]any); len(names) != 1 || names[0] != "DB_PASSWORD" {
		t.Fatalf("%v", res)
	}
	if f.h.Exists("/var/lib/nimvor-containers/compose/shop/staging") {
		t.Fatal("staging left behind")
	}
	st, err := f.call("compose.status", map[string]any{"name": "shop"})
	if err != nil {
		t.Fatal(err)
	}
	b, _ = json.Marshal(st)
	if strings.Contains(string(b), "hunter2") || st["yaml"] != simpleYAML || st["env_names"].([]any)[0] != "DB_PASSWORD" || st["running"] != float64(1) {
		t.Fatalf("status: %s", b)
	}
}

func TestAnEnvironmentLineWithTheKeepMarkerKeepsTheStoredValue(t *testing.T) {
	f, cf, _ := composeFx(t)
	cf.config = simpleConfig
	cf.ps = running("web")
	if _, err := f.composeJob("compose.deploy", map[string]any{"name": "shop", "yaml": simpleYAML, "env": "A=one\nB=two"}); err != nil {
		t.Fatal(err)
	}
	if _, err := f.composeJob("compose.deploy", map[string]any{"name": "shop", "yaml": simpleYAML, "env": "A=*****\nB=changed\nC=new"}); err != nil {
		t.Fatal(err)
	}
	if got := f.projectFile(".env"); got != "A=one\nB=changed\nC=new\n" {
		t.Fatalf(".env: %q", got)
	}
	for _, bad := range []string{"NEW=*****", "A=1\nA=2", "1BAD=x", "NOEQUALS"} {
		if _, err := f.call("compose.validate", map[string]any{"name": "shop", "yaml": simpleYAML, "env": bad}); err == nil {
			t.Errorf("%q accepted", bad)
		}
	}
}

func TestDeployRefusesAnUnsafeFileAndWritesNothing(t *testing.T) {
	f, cf, _ := composeFx(t)
	cf.config = `{"services":{"web":{"image":"x:1","privileged":true,"volumes":[{"type":"bind","source":"/","target":"/host"}]}}}`
	_, err := f.composeJob("compose.deploy", map[string]any{"name": "shop", "yaml": "services:\n  web:\n    image: x:1\n    privileged: true\n"})
	if err == nil || !strings.Contains(err.Error(), "privileged") || !strings.Contains(err.Error(), "cannot be mounted") {
		t.Fatalf("%v", err)
	}
	if f.h.Exists("/var/lib/nimvor-containers/compose/shop/compose.yaml") || cf.upCount != 0 {
		t.Fatal("something was written or started")
	}
}

func TestAFirstDeploymentThatDoesNotComeUpIsStoppedAndItsFilesKept(t *testing.T) {
	f, cf, _ := composeFx(t)
	cf.config = simpleConfig
	cf.upErr = true
	_, err := f.composeJob("compose.deploy", map[string]any{"name": "shop", "yaml": simpleYAML})
	if err == nil || !strings.Contains(err.Error(), "was stopped") {
		t.Fatalf("%v", err)
	}
	if len(f.calls("docker compose -p shop")) == 0 {
		t.Fatal("no compose calls")
	}
	var down bool
	for _, c := range f.h.Runner.Calls {
		down = down || strings.HasSuffix(c, " down --remove-orphans")
	}
	if !down {
		t.Fatalf("not stopped: %v", f.h.Runner.Calls)
	}
	if f.projectFile("compose.yaml") != simpleYAML {
		t.Fatal("files were not kept for fixing")
	}
}

func TestAnUpdateThatDoesNotStayUpGoesBackToThePreviousFiles(t *testing.T) {
	f, cf, _ := composeFx(t)
	cf.config = simpleConfig
	cf.ps = running("web")
	if _, err := f.composeJob("compose.deploy", map[string]any{"name": "shop", "yaml": simpleYAML, "env": "A=1"}); err != nil {
		t.Fatal(err)
	}
	v2 := strings.Replace(simpleYAML, "1.27", "1.28", 1)
	cf.config = strings.Replace(simpleConfig, "1.27", "1.28", 1)
	cf.psAfterUp = func() []map[string]any {
		if cf.upCount == 2 { // the update's up: the service crashes
			return []map[string]any{{"Service": "web", "State": "exited", "ExitCode": 1}}
		}
		return running("web")
	}
	_, err := f.composeJob("compose.deploy", map[string]any{"name": "shop", "yaml": v2, "env": "A=*****"})
	if err == nil || !strings.Contains(err.Error(), "previous version is running again") {
		t.Fatalf("%v", err)
	}
	if f.projectFile("compose.yaml") != simpleYAML || f.projectFile(".env") != "A=1\n" {
		t.Fatalf("files not restored: %q", f.projectFile("compose.yaml"))
	}
	if cf.upCount != 3 {
		t.Fatalf("up ran %d times (deploy, update, previous version)", cf.upCount)
	}
}

func TestExternalNetworksMustBeNimVorsOwn(t *testing.T) {
	f, cf, v := composeFx(t)
	cf.config = `{"services":{"web":{"image":"x:1","networks":{"n":null}}},"networks":{"n":{"external":true,"name":"theirs"}}}`
	v.nets["theirs"] = &netState{containers: map[string]string{}}
	m, _ := f.call("compose.validate", map[string]any{"name": "shop", "yaml": simpleYAML})
	if len(m["errors"].([]any)) != 1 || !strings.Contains(m["errors"].([]any)[0].(string), "not created by NimVor") {
		t.Fatalf("%v", m)
	}
	v.nets["theirs"].managed = true
	m, _ = f.call("compose.validate", map[string]any{"name": "shop", "yaml": simpleYAML})
	if len(m["errors"].([]any)) != 0 {
		t.Fatalf("%v", m)
	}
}

func TestControlRemoveAndLogs(t *testing.T) {
	f, cf, _ := composeFx(t)
	cf.config = simpleConfig
	cf.ps = running("web")
	f.composeJob("compose.deploy", map[string]any{"name": "shop", "yaml": simpleYAML})
	for _, verb := range []string{"start", "stop", "restart"} {
		if _, err := f.composeJob("compose."+verb, map[string]any{"name": "shop"}); err != nil {
			t.Fatal(verb, err)
		}
	}
	if _, err := f.composeJob("compose.update", map[string]any{"name": "shop"}); err != nil {
		t.Fatal(err)
	}
	var pulled, upped bool
	for _, c := range f.h.Runner.Calls {
		pulled = pulled || strings.HasSuffix(c, " pull")
		upped = upped || strings.HasSuffix(c, " up -d --remove-orphans")
	}
	if !pulled || !upped {
		t.Fatalf("update: pull=%v up=%v", pulled, upped)
	}
	m, err := f.call("compose.logs", map[string]any{"name": "shop", "service": "web", "tail": 999999})
	if err != nil || !strings.Contains(m["log"].(string), "listening") {
		t.Fatalf("%v %v", m, err)
	}
	got := f.calls("docker compose -p shop")
	last := got[len(got)-1]
	if !strings.HasSuffix(last, "logs --no-color --timestamps --tail 200 web") {
		t.Fatalf("logs line: %s", last)
	}
	if _, err := f.call("compose.logs", map[string]any{"name": "shop", "service": "web;id"}); err == nil {
		t.Fatal("bad service accepted")
	}
	// Removing keeps volumes unless asked.
	if _, err := f.composeJob("compose.remove", map[string]any{"name": "shop"}); err != nil {
		t.Fatal(err)
	}
	for _, c := range f.h.Runner.Calls {
		if strings.HasSuffix(c, " down --remove-orphans --volumes") {
			t.Fatal("volumes removed without being asked")
		}
	}
	if f.h.Exists("/var/lib/nimvor-containers/compose/shop") {
		t.Fatal("files kept after removal")
	}
	f.composeJob("compose.deploy", map[string]any{"name": "shop", "yaml": simpleYAML})
	f.composeJob("compose.remove", map[string]any{"name": "shop", "volumes": true})
	var withVols bool
	for _, c := range f.h.Runner.Calls {
		withVols = withVols || strings.HasSuffix(c, " down --remove-orphans --volumes")
	}
	if !withVols {
		t.Fatal("volumes were not removed when asked")
	}
	if _, err := f.call("compose.remove", map[string]any{"name": "ghost"}); err != nil {
		// accepted as a job; it fails inside
		_ = err
	}
	if _, err := f.composeJob("compose.remove", map[string]any{"name": "ghost"}); err == nil {
		t.Fatal("removed an application that is not there")
	}
}

func TestComposeListAndTheWriteGate(t *testing.T) {
	f, cf, _ := composeFx(t)
	cf.config = simpleConfig
	cf.ps = running("web")
	f.composeJob("compose.deploy", map[string]any{"name": "shop", "yaml": simpleYAML})
	m, err := f.call("compose.list", nil)
	if err != nil {
		t.Fatal(err)
	}
	apps := m["applications"].([]any)
	if len(apps) != 1 || apps[0].(map[string]any)["name"] != "shop" || apps[0].(map[string]any)["running"] != float64(1) {
		t.Fatalf("%v", apps)
	}
	r := actions.NewRegistry(false)
	Register(r, f.h.Env)
	for _, n := range []string{"compose.deploy", "compose.start", "compose.stop", "compose.restart", "compose.update", "compose.remove"} {
		if _, err := r.Lookup(n); err == nil {
			t.Errorf("%s callable with writes off", n)
		}
	}
	for _, n := range []string{"compose.validate", "compose.list", "compose.status", "compose.logs"} {
		if _, err := r.Lookup(n); err != nil {
			t.Errorf("%s: %v", n, err)
		}
	}
}

func TestAPortSomethingElseListensOnIsReportedButTheApplicationsOwnIsNot(t *testing.T) {
	f, cf, _ := composeFx(t)
	l, _ := net.Listen("tcp", "127.0.0.1:0")
	defer l.Close()
	busy := l.Addr().(*net.TCPAddr).Port
	cf.config = strings.ReplaceAll(simpleConfig, `"8080"`, fmt.Sprintf(`"%d"`, busy))
	m, _ := f.call("compose.validate", map[string]any{"name": "shop", "yaml": simpleYAML})
	if errs := m["errors"].([]any); len(errs) != 1 || !strings.Contains(errs[0].(string), "already in use") {
		t.Fatalf("%v", m)
	}
	// The application already publishes it: keeping it is fine.
	cf.ps = []map[string]any{{"Service": "web", "State": "running", "Publishers": []map[string]any{{"URL": "127.0.0.1", "PublishedPort": busy, "TargetPort": 80, "Protocol": "tcp"}}}}
	m, _ = f.call("compose.validate", map[string]any{"name": "shop", "yaml": simpleYAML})
	if len(m["errors"].([]any)) != 0 {
		t.Fatalf("own port refused: %v", m)
	}
	cf.config = `{"services":{"a":{"image":"x:1","ports":[{"host_ip":"127.0.0.1","target":1,"published":"31999"}]},"b":{"image":"x:1","ports":[{"host_ip":"127.0.0.1","target":2,"published":"31999"}]}}}`
	cf.ps = nil
	m, _ = f.call("compose.validate", map[string]any{"name": "shop", "yaml": simpleYAML})
	if !strings.Contains(fmt.Sprint(m["errors"]), "published twice") {
		t.Fatalf("%v", m)
	}
}

func TestFreePortsAreFreeAndBounded(t *testing.T) {
	f, _, _ := composeFx(t)
	m, err := f.call("container.free_ports", map[string]any{"count": 3})
	if err != nil {
		t.Fatal(err)
	}
	ports := m["ports"].([]any)
	if len(ports) != 3 {
		t.Fatalf("%v", ports)
	}
	for _, p := range ports {
		n := int(p.(float64))
		if n < 20000 || n >= 30000 {
			t.Fatalf("outside the range: %d", n)
		}
		l, err := net.Listen("tcp", fmt.Sprintf("127.0.0.1:%d", n))
		if err != nil {
			t.Fatalf("%d is not free", n)
		}
		l.Close()
	}
	if m, _ := f.call("container.free_ports", map[string]any{"count": 999}); len(m["ports"].([]any)) != 10 {
		t.Fatal("count is not bounded")
	}
}

func TestAComposeThatCannotBeCheckedSafelyIsRefusedPlainly(t *testing.T) {
	msg := composeMessage("unknown flag: --no-env-resolution", errors.New("exit status 16"))
	if msg != composeTooOld {
		t.Fatal(msg)
	}
	if other := composeMessage("yaml: line 2: bad", errors.New("exit status 1")); !strings.Contains(other, "could not read the file: yaml") {
		t.Fatal(other)
	}
}
