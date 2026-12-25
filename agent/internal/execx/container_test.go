package execx

import (
	"errors"
	"strings"
	"testing"
)

func TestContainerCommandsAreLimitedToTheListedShapes(t *testing.T) {
	ok := []string{
		"--version",
		"version --format {{json .}}",
		"info --format {{json .}}",
		"ps -a --format {{.State}}",
		"images --format {{.ID}}",
		"volume ls --format {{.Name}}",
		"network ls --format {{.Name}}",
	}
	for _, id := range []string{"docker", "podman"} {
		for _, l := range ok {
			if err := checkArgs(id, Opts{}, strings.Fields(l)); err != nil {
				t.Errorf("%s %s refused: %v", id, l, err)
			}
		}
	}
	bad := []string{
		"run --privileged alpine sh",
		"run alpine",
		"exec abc sh",
		"ps -a --format {{.State}} --no-trunc",
		"info",
		"info --format {{json .}} --debug",
		"-H tcp://0.0.0.0:2375 info --format {{json .}}",
		"--host unix:///x info --format {{json .}}",
		"rm -f abc",
		"system prune -af",
		"volume rm v1",
		"cp abc:/etc/shadow /tmp/x",
		"build /",
		"login",
	}
	for _, id := range []string{"docker", "podman"} {
		for _, l := range bad {
			err := checkArgs(id, Opts{}, strings.Fields(l))
			if !errors.Is(err, ErrNotAllowed) {
				t.Errorf("%s %s was allowed (%v)", id, l, err)
			}
		}
	}
	// "compose" is Docker's; Podman has no such command.
	if err := checkArgs("docker", Opts{}, []string{"compose", "version", "--short"}); err != nil {
		t.Error(err)
	}
	if err := checkArgs("podman", Opts{}, []string{"compose", "version", "--short"}); !errors.Is(err, ErrNotAllowed) {
		t.Error("podman compose allowed")
	}
}

func TestContainerCommandsRunAsRootOutsideTheAgentsSandbox(t *testing.T) {
	if !unconfined("docker", []string{"info", "--format", "{{json .}}"}) || !unconfined("podman", []string{"--version"}) {
		t.Fatal("not run through PID 1")
	}
	if unconfined("docker", []string{"run", "--privileged", "x"}) {
		t.Fatal("an unlisted command line would run unconfined")
	}
}
