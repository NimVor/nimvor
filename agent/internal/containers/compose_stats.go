package containers

import (
	"context"
	"os"

	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// ServiceStat is one container of an application: how it is doing and what it uses. The use is zero when it is not running.
type ServiceStat struct {
	Service   string `json:"service"`
	State     string `json:"state"`
	Health    string `json:"health"`
	ExitCode  int    `json:"exit_code"`
	Restarts  int    `json:"restarts"`
	StartedAt string `json:"started_at"`
	Stat
}

// AppStat is one application's containers.
type AppStat struct {
	Name     string        `json:"name"`
	Services []ServiceStat `json:"services"`
}

// ComposeStats reads one application (which must exist) or, when name is empty, every tenant application; all adds the
// applications administrators wrote (the administrator's dashboard). The runtime is
// asked for the use of all their containers together, fifty at a time.
func ComposeStats(ctx context.Context, env *host.Env, name string, all bool) ([]AppStat, error) {
	e, err := composeEngine(ctx, env)
	if err != nil {
		return nil, err
	}
	var projects []string
	if name != "" {
		if _, ok := readProjectFile(env, name, "compose.yaml"); !ok {
			_, err := composeInfo(ctx, env, e, name, false) // the "no such application" error
			return nil, err
		}
		projects = []string{name}
	} else {
		entries, _ := os.ReadDir(realPath(env, execx.ComposeDir))
		for _, d := range entries {
			if !d.IsDir() || !projectRe.MatchString(d.Name()) {
				continue
			}
			if m, err := readTenant(env, d.Name()); err != nil {
				continue
			} else if _, ok := readProjectFile(env, d.Name(), "compose.yaml"); m != nil || (all && ok) {
				projects = append(projects, d.Name())
			}
		}
	}
	apps, running := []AppStat{}, []string{}
	owner := map[string][2]int{} // container name: application, service
	for _, p := range projects {
		out, err := env.Runner.Run(ctx, e.ID, "ps", "-a", "--filter", "label=nimvor.compose="+p, "--format", "{{.Names}}")
		if err != nil {
			return nil, friendly("Could not list the application's containers.", host.Output(out), err)
		}
		var names []string
		for _, n := range lines(out) {
			if nameRe.MatchString(n) {
				names = append(names, n)
			}
		}
		cs, err := inspectMany(ctx, env, e, names)
		if err != nil {
			return nil, err
		}
		app := AppStat{Name: p, Services: []ServiceStat{}}
		for _, c := range cs {
			service := c.service
			if service == "" {
				service = c.Name
			}
			if c.Running && !c.Paused {
				owner[c.Name] = [2]int{len(apps), len(app.Services)}
				running = append(running, c.Name)
			}
			app.Services = append(app.Services, ServiceStat{Service: service, State: c.State, Health: c.Health, ExitCode: c.ExitCode, Restarts: c.RestartCount, StartedAt: c.StartedAt, Stat: Stat{Name: c.Name}})
		}
		apps = append(apps, app)
	}
	for len(running) > 0 {
		n := min(len(running), 50)
		stats, err := sample(ctx, env, e, running[:n])
		if err != nil {
			return nil, err
		}
		running = running[n:]
		for _, s := range stats {
			if at, ok := owner[s.Name]; ok {
				apps[at[0]].Services[at[1]].Stat = s
			}
		}
	}
	return apps, nil
}
