package containers

import (
	"encoding/json"
	"errors"
	"strings"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
)

type imageStore struct {
	images map[string]map[string]any // id -> inspect
	pulled []string
}

func (s *imageStore) add(id string, tags ...string) {
	if s.images == nil {
		s.images = map[string]map[string]any{}
	}
	s.images[id] = map[string]any{"Id": "sha256:" + id + "aaaaaaaa", "RepoTags": tags, "RepoDigests": []string{}, "Size": 7802737, "Created": "2026-04-16T23:53:26Z", "Os": "linux", "Architecture": "amd64", "Config": map[string]any{"Env": []string{"PATH=/usr/bin"}, "Cmd": []string{"nginx"}}}
}

func (s *imageStore) find(ref string) (string, bool) {
	for id, im := range s.images {
		if strings.HasPrefix(ref, id) {
			return id, true
		}
		for _, t := range im["RepoTags"].([]string) {
			if t == ref {
				return id, true
			}
		}
	}
	return "", false
}

func withImages(f *fx, d *fakeDaemon, s *imageStore) {
	base := d.respond(f)
	f.h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "docker" {
			key := strings.Join(args, " ")
			switch {
			case key == "images --format {{.ID}}":
				var out []string
				for i := range s.images {
					out = append(out, i, i) // one line per tag
				}
				return strings.Join(out, "\n"), nil, true
			case len(args) > 1 && args[0] == "image" && args[1] == "inspect":
				var out []string
				for _, r := range args[5:] {
					if i, ok := s.find(r); ok {
						b, _ := json.Marshal(s.images[i])
						out = append(out, string(b))
					}
				}
				if len(out) == 0 {
					return "Error: No such image: " + args[5], errors.New("exit 1"), true
				}
				return strings.Join(out, "\n"), nil, true
			case args[0] == "pull":
				if strings.Contains(args[2], "missing") {
					return "Error response from daemon: pull access denied for missing, repository does not exist or may require 'docker login'", errors.New("exit 1"), true
				}
				s.add("111111111111", args[2])
				s.pulled = append(s.pulled, args[2])
				return "Status: Downloaded newer image for " + args[2], nil, true
			case len(args) > 1 && args[0] == "image" && args[1] == "rm":
				i, _ := s.find(args[3])
				delete(s.images, i)
				return "Untagged: " + args[3], nil, true
			case key == "image prune -f":
				return "Deleted Images:\ndeleted: sha256:abc\n\nTotal reclaimed space: 7.8MB", nil, true
			case args[0] == "search":
				return `{"Description":"The WordPress rich content management system","IsOfficial":"true","Name":"wordpress","StarCount":"5898"}` + "\n" + `{"Description":"x","IsOfficial":"false","Name":"bad name!","StarCount":"1"}` + "\n" + `{"Description":"fork","IsOfficial":"false","Name":"someone/wordpress","StarCount":"7"}`, nil, true
			}
		}
		return base(id, args)
	}
}

func imagesFx(t *testing.T) (*fx, *fakeDaemon, *imageStore) {
	f, d := lifecycle(t)
	s := &imageStore{}
	withImages(f, d, s)
	return f, d, s
}

func TestImagesAreListedOnceWithTheContainersThatUseThem(t *testing.T) {
	f, d, s := imagesFx(t)
	s.add("bf8527eb54c3", "alpine:3.20")
	s.add("222222222222", "nginx:1.27", "nginx:stable")
	s.add("333333333333")
	d.add("web1", true, true)
	d.add("foreign", false, true)
	m, err := f.call("image.list", map[string]any{"engine": "docker"})
	if err != nil {
		t.Fatal(err)
	}
	list := m["images"].([]any)
	if len(list) != 3 {
		t.Fatalf("images: %v", list)
	}
	by := map[string]map[string]any{}
	for _, i := range list {
		i := i.(map[string]any)
		by[i["id"].(string)] = i
	}
	if u := by["bf8527eb54c3"]["used_by"].([]any); len(u) != 1 || u[0] != "web1" {
		t.Fatalf("used_by: %v", u)
	}
	if by["333333333333"]["dangling"] != true || by["222222222222"]["dangling"] != false {
		t.Fatalf("dangling: %v", by)
	}
	if len(by["222222222222"]["tags"].([]any)) != 2 {
		t.Fatalf("tags: %v", by["222222222222"])
	}
}

func TestPullRunsAsAJobAndReportsWhetherTheImageChanged(t *testing.T) {
	f, _, s := imagesFx(t)
	m, err := f.call("image.pull", map[string]any{"engine": "docker", "image": "nginx:1.27"})
	if err != nil {
		t.Fatal(err)
	}
	f.h.Env.Jobs.Drain()
	j, _ := f.h.Env.Jobs.Get(m["job_id"].(string))
	if j.Status != "succeeded" {
		t.Fatalf("job: %+v", j)
	}
	if len(s.pulled) != 1 || s.pulled[0] != "nginx:1.27" {
		t.Fatalf("pulled %v", s.pulled)
	}
	b, _ := json.Marshal(j.Result)
	if !strings.Contains(string(b), `"changed":true`) {
		t.Fatalf("result: %s", b)
	}
}

func TestPullExplainsAMissingImageAndRefusesBadNames(t *testing.T) {
	f, _, _ := imagesFx(t)
	m, err := f.call("image.pull", map[string]any{"engine": "docker", "image": "missing:1"})
	if err != nil {
		t.Fatal(err)
	}
	f.h.Env.Jobs.Drain()
	j, _ := f.h.Env.Jobs.Get(m["job_id"].(string))
	if j.Status != "failed" || !strings.Contains(j.Error, "could not be found") {
		t.Fatalf("job: %+v", j)
	}
	for _, bad := range []string{"nginx;id", "-x", "a b", "../x", ""} {
		if _, err := f.call("image.pull", map[string]any{"engine": "docker", "image": bad}); err == nil {
			t.Errorf("%q accepted", bad)
		}
	}
}

func TestAnImageUsedByAContainerIsNotRemoved(t *testing.T) {
	f, d, s := imagesFx(t)
	s.add("bf8527eb54c3", "alpine:3.20")
	s.add("222222222222", "nginx:1.27")
	d.add("web1", true, false)
	_, err := f.call("image.remove", map[string]any{"engine": "docker", "image": "alpine:3.20"})
	var ae *actions.Error
	if !errors.As(err, &ae) || ae.Status != 409 || !strings.Contains(ae.Message, "web1") {
		t.Fatalf("%v", err)
	}
	if len(f.calls("docker image rm")) != 0 {
		t.Fatal("the runtime was asked to remove a used image")
	}
	if _, err := f.call("image.remove", map[string]any{"engine": "docker", "image": "nginx:1.27"}); err != nil {
		t.Fatal(err)
	}
	if _, ok := s.images["222222222222"]; ok {
		t.Fatal("not removed")
	}
	if got := f.calls("docker image rm"); len(got) != 1 || strings.Contains(got[0], " -f") {
		t.Fatalf("remove line: %v", got)
	}
	if _, err := f.call("image.remove", map[string]any{"engine": "docker", "image": "nope:1"}); err == nil {
		t.Fatal("removed an image that is not there")
	}
}

func TestSearchReturnsBoundedCleanResults(t *testing.T) {
	f, _, _ := imagesFx(t)
	m, err := f.call("image.search", map[string]any{"engine": "docker", "term": "wordpress"})
	if err != nil {
		t.Fatal(err)
	}
	r := m["results"].([]any)
	if len(r) != 2 || r[0].(map[string]any)["official"] != true || r[0].(map[string]any)["stars"] != float64(5898) {
		t.Fatalf("results: %v", r)
	}
	for _, bad := range []string{"", "-x", "a b", "x;id", strings.Repeat("a", 200)} {
		if _, err := f.call("image.search", map[string]any{"engine": "docker", "term": bad}); err == nil {
			t.Errorf("%q accepted", bad)
		}
	}
	if got := f.calls("docker search"); len(got) != 1 || !strings.Contains(got[0], "--limit 25") {
		t.Fatalf("%v", got)
	}
}

func TestPruneOnlyCleansUnnamedImagesAndTheGateCoversPullRemovePrune(t *testing.T) {
	f, _, _ := imagesFx(t)
	if _, err := f.call("image.prune", map[string]any{"engine": "docker"}); err != nil {
		t.Fatal(err)
	}
	if got := f.calls("docker image prune"); len(got) != 1 || got[0] != "docker image prune -f" {
		t.Fatalf("%v", got)
	}
	r := actions.NewRegistry(false)
	Register(r, f.h.Env)
	for _, n := range []string{"image.pull", "image.remove", "image.prune"} {
		if _, err := r.Lookup(n); err == nil {
			t.Errorf("%s callable with writes off", n)
		}
	}
	for _, n := range []string{"image.list", "image.inspect", "image.search"} {
		if _, err := r.Lookup(n); err != nil {
			t.Errorf("%s: %v", n, err)
		}
	}
}
