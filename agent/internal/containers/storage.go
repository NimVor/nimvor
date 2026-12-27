package containers

import (
	"context"
	"encoding/json"
	"maps"
	"slices"

	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// VolumeUse is one named volume of an application and how much it holds.
type VolumeUse struct {
	Name      string  `json:"name"`
	SizeMB    float64 `json:"size_mb"`
	SizeKnown bool    `json:"size_known"`
}

// ComposeStorage measures the named volumes an application's file declares. A volume Compose has not created yet holds
// nothing. Complete is false when a volume could not be counted, so a total is never presented as exact when it is not.
func ComposeStorage(ctx context.Context, env *host.Env, name string) (any, error) {
	e, err := composeEngine(ctx, env)
	if err != nil {
		return nil, err
	}
	if _, err := composeInfo(ctx, env, e, name, false); err != nil {
		return nil, err
	}
	out, err := env.Runner.RunWith(ctx, e.ID, execx.Opts{}, composeArgs(name, false, true, "config", "--format", "json", "--no-env-resolution")...)
	var cfg struct {
		Volumes map[string]struct {
			Name     string `json:"name"`
			External bool   `json:"external"`
		} `json:"volumes"`
	}
	if err != nil || json.Unmarshal(out, &cfg) != nil {
		return nil, friendly("Could not read the application's volumes.", host.Output(out), err)
	}
	list, total, complete := []VolumeUse{}, 0.0, true
	for _, key := range slices.Sorted(maps.Keys(cfg.Volumes)) {
		v := cfg.Volumes[key]
		if v.External || !volumeRe.MatchString(v.Name) {
			continue
		}
		u := VolumeUse{Name: key, SizeKnown: true}
		if found, _ := readVolumes(ctx, env, e, []string{v.Name}); len(found) > 0 {
			if dir, err := dataDir(ctx, env, e, v.Name); err == nil {
				sz, ok := dirSize(ctx, dir)
				u.SizeMB, u.SizeKnown = float64(int(float64(sz)/(1<<20)*10+0.5))/10, ok
			} else {
				u.SizeKnown = false
			}
		}
		total += u.SizeMB
		complete = complete && u.SizeKnown
		list = append(list, u)
	}
	return map[string]any{"volumes": list, "total_mb": total, "complete": complete}, nil
}
