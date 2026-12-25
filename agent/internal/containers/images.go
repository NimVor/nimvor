package containers

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
)

var searchRe = regexp.MustCompile(`^[a-zA-Z0-9][a-zA-Z0-9._/-]{0,127}$`)

// Image is an image in a runtime's store. UsedBy lists the NimVor containers that use it; the runtime itself
// refuses to remove an image any container (NimVor's or not) still needs.
type Image struct {
	Engine       string   `json:"engine"`
	ID           string   `json:"id"`
	Tags         []string `json:"tags"`
	Digests      []string `json:"digests"`
	SizeMB       float64  `json:"size_mb"`
	Created      string   `json:"created"`
	OS           string   `json:"os"`
	Architecture string   `json:"architecture"`
	Dangling     bool     `json:"dangling"`
	UsedBy       []string `json:"used_by"`
}

type imageJSON struct {
	ID           string   `json:"Id"`
	RepoTags     []string `json:"RepoTags"`
	RepoDigests  []string `json:"RepoDigests"`
	Size         int64    `json:"Size"`
	Created      string   `json:"Created"`
	OS           string   `json:"Os"`
	Architecture string   `json:"Architecture"`
}

func shortID(id string) string {
	id = strings.TrimPrefix(id, "sha256:")
	if len(id) > 12 {
		return id[:12]
	}
	return id
}

func (j imageJSON) image(engine string) Image {
	im := Image{Engine: engine, ID: shortID(j.ID), Tags: []string{}, Digests: []string{}, SizeMB: float64(j.Size) / (1 << 20), Created: j.Created, OS: j.OS, Architecture: j.Architecture, UsedBy: []string{}}
	for _, t := range j.RepoTags {
		if t != "" && t != "<none>:<none>" {
			im.Tags = append(im.Tags, t)
		}
	}
	for _, d := range j.RepoDigests {
		if d != "" && !strings.HasPrefix(d, "<none>") {
			im.Digests = append(im.Digests, d)
		}
	}
	im.Dangling = len(im.Tags) == 0
	im.SizeMB = float64(int(im.SizeMB*10+0.5)) / 10
	return im
}

func inspectImages(ctx context.Context, env *host.Env, e Engine, refs []string) ([]Image, error) {
	var out []Image
	for len(refs) > 0 {
		n := len(refs)
		if n > 100 {
			n = 100
		}
		args := append([]string{"image", "inspect", "--format", "{{json .}}", "--"}, refs[:n]...)
		refs = refs[n:]
		b, err := env.Runner.Run(ctx, e.ID, args...)
		if err != nil && len(b) == 0 {
			return nil, friendly("Could not read the images.", host.Output(b), err)
		}
		for _, l := range lines(b) {
			var j imageJSON
			if json.Unmarshal([]byte(l), &j) == nil && j.ID != "" {
				out = append(out, j.image(e.ID))
			}
		}
	}
	return out, nil
}

// usage maps image IDs to the NimVor containers that use them.
func usage(ctx context.Context, env *host.Env, e Engine) map[string][]string {
	use := map[string][]string{}
	list, err := inspectManagedImageIDs(ctx, env, e)
	if err != nil {
		return use
	}
	for id, names := range list {
		use[id] = names
	}
	return use
}

func inspectManagedImageIDs(ctx context.Context, env *host.Env, e Engine) (map[string][]string, error) {
	cs, err := List(ctx, env, e)
	if err != nil {
		return nil, err
	}
	out := map[string][]string{}
	for _, c := range cs {
		if c.ImageID != "" {
			out[c.ImageID] = append(out[c.ImageID], c.Name)
		}
	}
	return out, nil
}

// ListImages returns the images in the runtime's store, largest first.
func ListImages(ctx context.Context, env *host.Env, e Engine) ([]Image, error) {
	if err := ready(ctx, env, e); err != nil {
		return nil, err
	}
	b, err := env.Runner.Run(ctx, e.ID, "images", "--format", "{{.ID}}")
	if err != nil {
		return nil, friendly("Could not list the images.", host.Output(b), err)
	}
	seen := map[string]bool{}
	var ids []string
	for _, id := range lines(b) {
		if !seen[id] && imageRefRe.MatchString(id) {
			seen[id] = true
			ids = append(ids, id)
		}
	}
	list, err := inspectImages(ctx, env, e, ids)
	if err != nil {
		return nil, err
	}
	use := usage(ctx, env, e)
	for i := range list {
		if names := use[list[i].ID]; names != nil {
			sort.Strings(names)
			list[i].UsedBy = names
		}
	}
	sort.Slice(list, func(a, b int) bool { return list[a].SizeMB > list[b].SizeMB })
	if list == nil {
		list = []Image{}
	}
	return list, nil
}

var imageRefRe = regexp.MustCompile(`^[a-zA-Z0-9][a-zA-Z0-9._/:@-]{0,254}$`)

func checkRef(ref string) error {
	if !imageRefRe.MatchString(ref) || strings.Contains(ref, "..") {
		return invalid("That is not a valid image name. Use something like nginx:1.27 or ghcr.io/owner/app:tag.")
	}
	return nil
}

// InspectImage reads one image.
func InspectImage(ctx context.Context, env *host.Env, e Engine, ref string) (Image, error) {
	if err := checkRef(ref); err != nil {
		return Image{}, err
	}
	if err := ready(ctx, env, e); err != nil {
		return Image{}, err
	}
	list, err := inspectImages(ctx, env, e, []string{ref})
	if err != nil {
		return Image{}, err
	}
	if len(list) == 0 {
		return Image{}, actions.NotFound("There is no image " + ref + " on this server.")
	}
	im := list[0]
	if names := usage(ctx, env, e)[im.ID]; names != nil {
		sort.Strings(names)
		im.UsedBy = names
	}
	return im, nil
}

// Pull downloads an image (a job: it can take minutes). Nothing running is changed: a container keeps using the
// image it was created from until it is recreated.
func Pull(ctx context.Context, env *host.Env, e Engine, ref string, log io.Writer) (any, error) {
	before, _ := inspectImages(ctx, env, e, []string{ref})
	fmt.Fprintf(log, "Downloading %s\n", ref)
	out, err := env.Runner.RunWith(ctx, e.ID, execxOpts(log), "pull", "--", ref)
	if err != nil {
		return nil, friendly("The image could not be downloaded.", host.Output(out), err)
	}
	im, err := InspectImage(ctx, env, e, ref)
	if err != nil {
		return nil, err
	}
	res := map[string]any{"image": im, "changed": len(before) == 0 || before[0].ID != im.ID}
	return res, nil
}

// RemoveImage removes one image unless a NimVor container uses it; the runtime refuses the rest.
func RemoveImage(ctx context.Context, env *host.Env, e Engine, ref string) (any, error) {
	im, err := InspectImage(ctx, env, e, ref)
	if err != nil {
		return nil, err
	}
	if len(im.UsedBy) > 0 {
		return nil, actions.Conflict("The image is used by " + strings.Join(im.UsedBy, ", ") + ". Remove or recreate those containers first.")
	}
	if out, err := env.Runner.Run(ctx, e.ID, "image", "rm", "--", ref); err != nil {
		low := strings.ToLower(host.Output(out))
		if strings.Contains(low, "in use") || strings.Contains(low, "being used") || strings.Contains(low, "must be forced") || strings.Contains(low, "depends on") {
			return nil, actions.Conflict("A container on this server (not necessarily one NimVor created) still uses this image, so it was not removed.")
		}
		return nil, friendly("The image could not be removed.", host.Output(out), err)
	}
	return map[string]any{"removed": ref, "id": im.ID}, nil
}

// PruneImages removes images that have no name and no container (what a re-pulled tag leaves behind). Images with
// a name are never removed here.
func PruneImages(ctx context.Context, env *host.Env, e Engine) (any, error) {
	if err := ready(ctx, env, e); err != nil {
		return nil, err
	}
	out, err := env.Runner.Run(ctx, e.ID, "image", "prune", "-f")
	if err != nil {
		return nil, friendly("Could not clean up the images.", host.Output(out), err)
	}
	return map[string]any{"output": strings.TrimSpace(string(out))}, nil
}

// SearchResult is one registry hit.
type SearchResult struct {
	Name        string `json:"name"`
	Description string `json:"description"`
	Stars       int    `json:"stars"`
	Official    bool   `json:"official"`
}

func toInt(v any) int {
	switch t := v.(type) {
	case float64:
		return int(t)
	case string:
		n, _ := strconv.Atoi(t)
		return n
	}
	return 0
}

func toBool(v any) bool {
	switch t := v.(type) {
	case bool:
		return t
	case string:
		return t == "true" || t == "[OK]"
	}
	return false
}

// Search asks the default registry for images matching a word.
func Search(ctx context.Context, env *host.Env, e Engine, term string) (any, error) {
	term = strings.TrimSpace(term)
	if !searchRe.MatchString(term) {
		return nil, invalid("Search for a name such as wordpress or postgres.")
	}
	if err := ready(ctx, env, e); err != nil {
		return nil, err
	}
	cctx, cancel := context.WithTimeout(ctx, 40*time.Second)
	defer cancel()
	out, err := env.Runner.Run(cctx, e.ID, "search", "--limit", "25", "--format", "{{json .}}", term)
	if err != nil && len(out) == 0 {
		return nil, actions.Failed("The registry could not be reached for the search. Check this server's internet access.", shorten(host.Output(out), err))
	}
	res := []SearchResult{}
	for _, l := range lines(out) {
		var m map[string]any
		if json.Unmarshal([]byte(l), &m) != nil {
			continue
		}
		name, _ := m["Name"].(string)
		if !imageRefRe.MatchString(name) {
			continue
		}
		desc, _ := m["Description"].(string)
		if len(desc) > 300 {
			desc = desc[:300] + "…"
		}
		stars := toInt(m["StarCount"])
		if stars == 0 {
			stars = toInt(m["Stars"])
		}
		res = append(res, SearchResult{Name: name, Description: desc, Stars: stars, Official: toBool(m["IsOfficial"]) || toBool(m["Official"])})
	}
	return map[string]any{"term": term, "results": res}, nil
}
