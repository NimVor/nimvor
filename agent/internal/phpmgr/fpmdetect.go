package phpmgr

import (
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/host"
	"github.com/NimVor/nimvor/agent/internal/monitoring"
)

// FPMDetected is what the server looks like for sizing PHP-FPM: the memory
// and CPU cores it has, and what the running workers of one PHP version use.
// Nothing here is guessed: a value that could not be read is 0.
type FPMDetected struct {
	MemoryMB        int `json:"memory_mb"`
	Cores           int `json:"cores"`
	Pools           int `json:"pools"`             // NimVor pools (websites) of this version
	Workers         int `json:"workers"`           // running workers of this version
	AvgWorkerMB     int `json:"avg_worker_mb"`     // average resident memory of those workers (0: none running)
	LargestWorkerMB int `json:"largest_worker_mb"` // the largest of them
}

// DetectFPM reads /proc: the memory and cores of the server and the workers
// of the PHP-FPM master of version v (children of the master whose command
// line names the version's php-fpm.conf).
func DetectFPM(env *host.Env, v string) FPMDetected {
	var d FPMDetected
	proc := env.Cfg.ProcDir
	if b, err := os.ReadFile(filepath.Join(proc, "meminfo")); err == nil {
		if m, err := monitoring.ParseMeminfo(b); err == nil {
			d.MemoryMB = int(m.TotalBytes >> 20)
		}
	}
	if b, err := os.ReadFile(filepath.Join(proc, "cpuinfo")); err == nil {
		d.Cores = monitoring.ParseCPUInfo(b).Cores
	}
	if files, err := env.Root.Glob(filepath.Join(env.M.PoolDir(v), "nimvor-*.conf")); err == nil {
		for _, f := range files {
			if filepath.Base(f) != "nimvor-global.conf" {
				d.Pools++
			}
		}
	}
	entries, err := os.ReadDir(proc)
	if err != nil {
		return d
	}
	masters := map[int]bool{}
	type proc1 struct{ pid, ppid, rssKB int }
	var all []proc1
	marker := "/php/" + v + "/fpm/"
	for _, e := range entries {
		pid, err := strconv.Atoi(e.Name())
		if err != nil {
			continue
		}
		cmd, err := os.ReadFile(filepath.Join(proc, e.Name(), "cmdline"))
		if err != nil {
			continue
		}
		line := strings.ReplaceAll(string(cmd), "\x00", " ")
		if strings.Contains(line, "php-fpm: master process") && strings.Contains(line, marker) {
			masters[pid] = true
			continue
		}
		if !strings.HasPrefix(line, "php-fpm: pool ") {
			continue
		}
		st, err := os.ReadFile(filepath.Join(proc, e.Name(), "status"))
		if err != nil {
			continue
		}
		p := proc1{pid: pid}
		for _, l := range strings.Split(string(st), "\n") {
			if k, val, ok := strings.Cut(l, ":"); ok {
				f := strings.Fields(val)
				if len(f) == 0 {
					continue
				}
				n, _ := strconv.Atoi(f[0])
				switch k {
				case "PPid":
					p.ppid = n
				case "VmRSS":
					p.rssKB = n
				}
			}
		}
		all = append(all, p)
	}
	var rss []int
	for _, p := range all {
		if masters[p.ppid] && p.rssKB > 0 {
			rss = append(rss, p.rssKB)
		}
	}
	d.Workers = len(rss)
	if d.Workers > 0 {
		sort.Ints(rss)
		sum := 0
		for _, r := range rss {
			sum += r
		}
		d.AvgWorkerMB = max(1, sum/len(rss)/1024)
		d.LargestWorkerMB = max(1, rss[len(rss)-1]/1024)
	}
	return d
}
