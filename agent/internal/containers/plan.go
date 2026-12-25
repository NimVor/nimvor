package containers

import (
	"context"
	"fmt"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// Plan is what creating a container would do, found out without doing any of it.
type Plan struct {
	OK       bool     `json:"ok"`
	Errors   []string `json:"errors"`
	Warnings []string `json:"warnings"`
	Notes    []string `json:"notes"`
	// Download: the image is not on this server yet and will be downloaded first.
	Download bool `json:"download"`
}

func msg(err error) string {
	var ae *actions.Error
	if ok := asActionsError(err, &ae); ok {
		return ae.Message
	}
	return err.Error()
}

func asActionsError(err error, t **actions.Error) bool {
	ae, ok := err.(*actions.Error)
	if ok {
		*t = ae
	}
	return ok
}

// PlanCreate checks a creation request against the server as it is now: format, name, ports, volumes, network and
// image. It changes nothing.
func PlanCreate(ctx context.Context, env *host.Env, e Engine, r CreateRequest) Plan {
	p := Plan{Errors: []string{}, Warnings: []string{}, Notes: []string{}}
	if err := ready(ctx, env, e); err != nil {
		p.Errors = append(p.Errors, msg(err))
		return p
	}
	if err := r.validate(); err != nil {
		p.Errors = append(p.Errors, msg(err))
		return p
	}
	if existing, _ := inspectMany(ctx, env, e, []string{r.Name}); len(existing) > 0 {
		p.Errors = append(p.Errors, "A container named "+r.Name+" already exists.")
	}
	for _, pm := range r.Ports {
		if err := portFree(pm); err != nil {
			p.Errors = append(p.Errors, msg(err))
		}
		if !isLoopback(pm.HostIP) {
			p.Warnings = append(p.Warnings, fmt.Sprintf("Port %d will be reachable from other computers. Docker may open it in the firewall by itself.", pm.HostPort))
		}
	}
	if err := checkVolumes(ctx, env, e, r, true); err != nil {
		p.Errors = append(p.Errors, msg(err))
	}
	if err := checkNetwork(ctx, env, e, r.Network); err != nil {
		p.Errors = append(p.Errors, msg(err))
	}
	if list, _ := inspectImages(ctx, env, e, []string{r.Image}); len(list) == 0 {
		p.Download = true
		p.Notes = append(p.Notes, "The image is not on this server yet and will be downloaded first. That can take a few minutes.")
	}
	tag := r.Image[strings.LastIndex(r.Image, "/")+1:]
	if !strings.ContainsAny(tag, ":@") || strings.HasSuffix(tag, ":latest") {
		p.Warnings = append(p.Warnings, "The image has no fixed version (or uses “latest”), so recreating the container later can bring a different version.")
	}
	if len(r.Ports) == 0 {
		p.Notes = append(p.Notes, "No port is published: the container can only be reached from other containers on its network.")
	}
	if r.Memory == "" {
		p.Notes = append(p.Notes, "No memory limit: the container may use all the memory of this server.")
	}
	if r.Restart == "no" {
		p.Notes = append(p.Notes, "The container will not start again by itself after a reboot or a crash.")
	}
	p.OK = len(p.Errors) == 0
	return p
}
