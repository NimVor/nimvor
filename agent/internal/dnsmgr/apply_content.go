package dnsmgr

import (
	"context"
	"sort"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// applyContent writes a zone file that is already rendered (with its serial), checks it with the nameserver's own checker, loads it and
// verifies that the nameserver serves the new serial; it restores the previous files when any step fails. The caller holds mu and has
// checked that the DNS server is set up.
func applyContent(ctx context.Context, env *host.Env, zone string, secondaries []string, content string, serial uint32) (any, error) {
	d := active(env)
	p := pathsFor(env, d)
	file := p.zoneFile(zone)
	z := struct {
		Name        string
		Secondaries []string
	}{zone, secondaries}
	zones := listZones(env, p)
	found := false
	for i := range zones {
		if zones[i].Name == z.Name {
			zones[i].Secondaries = z.Secondaries
			found = true
		}
	}
	if !found {
		zones = append(zones, zoneInfo{Name: z.Name, Secondaries: z.Secondaries})
		sort.Slice(zones, func(i, j int) bool { return zones[i].Name < zones[j].Name })
	}
	signed := signedZones(env, p)
	oldList, _ := env.Root.ReadFile(p.list)
	newList := d.renderList(env, p, zones, signed)
	listChanged := string(oldList) != newList
	owner := zoneOwner(env, d)
	set := env.Changes("dns-zone")
	set.Write(file, []byte(content), 0o640, owner)
	set.Write(p.list, []byte(newList), 0o640, owner)
	applied, err := set.Commit(func() error {
		if err := d.checkZone(ctx, env, p, z.Name, file); err != nil {
			return err
		}
		return d.checkConf(ctx, env, p)
	})
	if err != nil {
		return nil, host.FailWithValidation("The zone was not saved", err)
	}
	if !d.running(ctx, env) {
		return map[string]any{"zone": z.Name, "serial": serial, "loaded": false, "warning": d.label() + " is not running; the zone is loaded when it starts."}, nil
	}
	undo := func() {
		applied.Rollback()
		d.activate(ctx, env, z.Name, found, true)
	}
	if err := d.activate(ctx, env, z.Name, found, listChanged); err != nil {
		undo()
		return nil, actions.Failed(d.label()+" did not load the zone; the previous version was restored.", err.Error())
	}
	if err := d.afterApply(ctx, env, p, z.Name, z.Secondaries); err != nil {
		undo()
		return nil, actions.Failed(d.label()+" did not accept the zone's secondaries; the previous version was restored.", err.Error())
	}
	if err := verify(ctx, env, d.label(), z.Name, serial, signed[z.Name]); err != nil {
		undo()
		return nil, actions.Failed(d.label()+" did not serve the new zone; the previous version was restored.", err.Error())
	}
	return map[string]any{"zone": z.Name, "serial": serial, "loaded": true}, nil
}
