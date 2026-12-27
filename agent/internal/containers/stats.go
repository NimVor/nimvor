package containers

import (
	"context"
	"encoding/json"
	"strconv"
	"strings"
	"unicode"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// Stat is one running container's use of the server, at the moment it was asked.
type Stat struct {
	Name         string  `json:"name"`
	CPUPercent   float64 `json:"cpu_percent"`
	MemBytes     int64   `json:"mem_bytes"`
	MemLimit     int64   `json:"mem_limit_bytes"`
	MemPercent   float64 `json:"mem_percent"`
	NetRxBytes   int64   `json:"net_rx_bytes"`
	NetTxBytes   int64   `json:"net_tx_bytes"`
	BlockRead    int64   `json:"block_read_bytes"`
	BlockWritten int64   `json:"block_write_bytes"`
	PIDs         int     `json:"pids"`
}

// bytesOf reads "904KiB", "7.803MB", "1.5 GiB" and "0B".
func bytesOf(s string) int64 {
	s = strings.TrimSpace(s)
	i := 0
	for i < len(s) && (unicode.IsDigit(rune(s[i])) || s[i] == '.') {
		i++
	}
	n, err := strconv.ParseFloat(s[:i], 64)
	if err != nil {
		return 0
	}
	mult := map[string]float64{"": 1, "b": 1, "kb": 1e3, "mb": 1e6, "gb": 1e9, "tb": 1e12, "kib": 1 << 10, "mib": 1 << 20, "gib": 1 << 30, "tib": 1 << 40}
	m, ok := mult[strings.ToLower(strings.TrimSpace(s[i:]))]
	if !ok {
		return 0
	}
	return int64(n * m)
}

func percentOf(s string) float64 {
	f, _ := strconv.ParseFloat(strings.TrimSpace(strings.TrimSuffix(strings.TrimSpace(s), "%")), 64)
	return f
}

func pair(s string) (int64, int64) {
	a, b, _ := strings.Cut(s, "/")
	return bytesOf(a), bytesOf(b)
}

func anyString(m map[string]any, keys ...string) string {
	for _, k := range keys {
		switch v := m[k].(type) {
		case string:
			return v
		case float64:
			return strconv.FormatFloat(v, 'f', -1, 64)
		}
	}
	return ""
}

// Stats samples the running NimVor containers (all of them, or the names given): one command for all, no polling inside the agent.
func Stats(ctx context.Context, env *host.Env, e Engine, names []string) ([]Stat, error) {
	if err := ready(ctx, env, e); err != nil {
		return nil, err
	}
	if len(names) == 0 {
		cs, err := List(ctx, env, e)
		if err != nil {
			return nil, err
		}
		for _, c := range cs {
			if c.Running && !c.Paused {
				names = append(names, c.Name)
			}
		}
	} else {
		for _, n := range names {
			c, err := Inspect(ctx, env, e, n)
			if err != nil {
				return nil, err
			}
			if !c.Running {
				return nil, actions.Conflict(n + " is not running, so it uses nothing right now.")
			}
		}
	}
	if len(names) == 0 {
		return []Stat{}, nil
	}
	if len(names) > 50 {
		names = names[:50]
	}
	return sample(ctx, env, e, names)
}

// sample asks the runtime once for the use of the running containers named.
func sample(ctx context.Context, env *host.Env, e Engine, names []string) ([]Stat, error) {
	args := append([]string{"stats", "--no-stream", "--format", "{{json .}}", "--"}, names...)
	out, err := env.Runner.Run(ctx, e.ID, args...)
	if err != nil && len(out) == 0 {
		return nil, friendly("Could not read the containers' use of the server.", host.Output(out), err)
	}
	list := []Stat{}
	for _, l := range lines(out) {
		var m map[string]any
		if json.Unmarshal([]byte(l), &m) != nil {
			continue
		}
		name := anyString(m, "Name", "name")
		if !nameRe.MatchString(name) {
			continue
		}
		s := Stat{Name: name, CPUPercent: percentOf(anyString(m, "CPUPerc", "cpu_percent", "CPU")), MemPercent: percentOf(anyString(m, "MemPerc", "mem_percent"))}
		s.MemBytes, s.MemLimit = pair(anyString(m, "MemUsage", "mem_usage"))
		s.NetRxBytes, s.NetTxBytes = pair(anyString(m, "NetIO", "net_io"))
		s.BlockRead, s.BlockWritten = pair(anyString(m, "BlockIO", "block_io"))
		s.PIDs, _ = strconv.Atoi(anyString(m, "PIDs", "pids"))
		list = append(list, s)
	}
	return list, nil
}

// Disk is what one kind of object uses on the runtime's disk.
type Disk struct {
	Type        string `json:"type"`
	Count       int    `json:"count"`
	Active      int    `json:"active"`
	SizeBytes   int64  `json:"size_bytes"`
	Reclaimable int64  `json:"reclaimable_bytes"`
}

// DiskUsage is "system df": images, containers, volumes and build cache.
func DiskUsage(ctx context.Context, env *host.Env, e Engine) []Disk {
	out, err := env.Runner.Run(ctx, e.ID, "system", "df", "--format", "{{json .}}")
	list := []Disk{}
	if err != nil && len(out) == 0 {
		return list
	}
	for _, l := range lines(out) {
		var m map[string]any
		if json.Unmarshal([]byte(l), &m) != nil {
			continue
		}
		d := Disk{Type: anyString(m, "Type", "type")}
		d.Count, _ = strconv.Atoi(anyString(m, "TotalCount", "total"))
		d.Active, _ = strconv.Atoi(anyString(m, "Active", "active"))
		d.SizeBytes = bytesOf(anyString(m, "Size", "size"))
		rec, _, _ := strings.Cut(anyString(m, "Reclaimable", "reclaimable"), "(")
		d.Reclaimable = bytesOf(rec)
		if d.Type != "" {
			list = append(list, d)
		}
	}
	return list
}

// Overview is the Containers dashboard for one runtime.
type Overview struct {
	Runtime    Status  `json:"runtime"`
	Total      int     `json:"total"`
	Running    int     `json:"running"`
	Paused     int     `json:"paused"`
	Stopped    int     `json:"stopped"`
	Restarting int     `json:"restarting"`
	Unhealthy  int     `json:"unhealthy"`
	CPUPercent float64 `json:"cpu_percent"`
	MemBytes   int64   `json:"mem_bytes"`
	NetRx      int64   `json:"net_rx_bytes"`
	NetTx      int64   `json:"net_tx_bytes"`
	Disk       []Disk  `json:"disk"`
	Busiest    []Stat  `json:"busiest"`
}

// BuildOverview counts the NimVor containers by state and adds up what the running ones use.
func BuildOverview(ctx context.Context, env *host.Env, e Engine) (Overview, error) {
	o := Overview{Runtime: Detect(ctx, env, e.ID), Disk: []Disk{}, Busiest: []Stat{}}
	if !o.Runtime.Reachable {
		return o, nil
	}
	cs, err := List(ctx, env, e)
	if err != nil {
		return o, err
	}
	for _, c := range cs {
		o.Total++
		switch {
		case c.Paused:
			o.Paused++
		case c.State == "restarting":
			o.Restarting++
		case c.Running:
			o.Running++
		default:
			o.Stopped++
		}
		if c.Health == "unhealthy" {
			o.Unhealthy++
		}
	}
	if st, err := Stats(ctx, env, e, nil); err == nil {
		for _, s := range st {
			o.CPUPercent += s.CPUPercent
			o.MemBytes += s.MemBytes
			o.NetRx += s.NetRxBytes
			o.NetTx += s.NetTxBytes
		}
		sortStats(st)
		if len(st) > 5 {
			st = st[:5]
		}
		o.Busiest = st
	}
	o.Disk = DiskUsage(ctx, env, e)
	return o, nil
}

func sortStats(l []Stat) {
	for i := 1; i < len(l); i++ {
		for j := i; j > 0 && l[j].CPUPercent+float64(l[j].MemBytes)/1e9 > l[j-1].CPUPercent+float64(l[j-1].MemBytes)/1e9; j-- {
			l[j], l[j-1] = l[j-1], l[j]
		}
	}
}
