package containers

import (
	"errors"
	"strings"
	"testing"
)

func statsFx(t *testing.T) (*fx, *fakeDaemon) {
	f, d := lifecycle(t)
	base := f.h.Respond
	f.h.Respond = func(id string, args []string) (string, error, bool) {
		if id == "docker" && args[0] == "stats" {
			var out []string
			for _, n := range args[5:] {
				out = append(out, `{"BlockIO":"1.5MB / 2kB","CPUPerc":"12.50%","Container":"`+n+`","MemPerc":"1.00%","MemUsage":"904KiB / 15.71GiB","Name":"`+n+`","NetIO":"1kB / 2MiB","PIDs":"3"}`)
			}
			return strings.Join(out, "\n"), nil, true
		}
		if id == "docker" && strings.Join(args, " ") == "system df --format {{json .}}" {
			return `{"Active":"1","Reclaimable":"1.2GB (80%)","Size":"1.5GB","TotalCount":"5","Type":"Images"}` + "\n" + `{"Active":"0","Reclaimable":"0B","Size":"0B","TotalCount":"0","Type":"Local Volumes"}`, nil, true
		}
		return base(id, args)
	}
	return f, d
}

func TestStatsAreParsedIntoNumbersForTheRunningContainersOnly(t *testing.T) {
	f, d := statsFx(t)
	d.add("up", true, true)
	d.add("down", true, false)
	m, err := f.call("container.stats", map[string]any{"engine": "docker"})
	if err != nil {
		t.Fatal(err)
	}
	list := m["stats"].([]any)
	if len(list) != 1 {
		t.Fatalf("%v", list)
	}
	s := list[0].(map[string]any)
	want := map[string]float64{"cpu_percent": 12.5, "mem_bytes": 904 * 1024, "mem_limit_bytes": 15.71 * (1 << 30), "mem_percent": 1, "net_rx_bytes": 1000, "net_tx_bytes": 2 << 20, "block_read_bytes": 1.5e6, "block_write_bytes": 2000, "pids": 3}
	for k, v := range want {
		if got := s[k].(float64); got < v*0.999 || got > v*1.001 {
			t.Errorf("%s = %v, want %v", k, got, v)
		}
	}
	if s["name"] != "up" {
		t.Fatalf("%v", s)
	}
	if got := f.calls("docker stats"); len(got) != 1 || !strings.HasSuffix(got[0], "-- up") {
		t.Fatalf("one sample for the running container only: %v", got)
	}
}

func TestStatsOfOneContainerRefuseAStoppedOrForeignOne(t *testing.T) {
	f, d := statsFx(t)
	d.add("up", true, true)
	d.add("down", true, false)
	d.add("foreign", false, true)
	if _, err := f.call("container.stats", map[string]any{"engine": "docker", "name": "up"}); err != nil {
		t.Fatal(err)
	}
	for _, n := range []string{"down", "foreign", "ghost", "-x"} {
		if _, err := f.call("container.stats", map[string]any{"engine": "docker", "name": n}); err == nil {
			t.Errorf("%s accepted", n)
		}
	}
	// No running container: an empty answer, no command.
	d2 := len(f.calls("docker stats"))
	delete(d.c, "up")
	m, err := f.call("container.stats", map[string]any{"engine": "docker"})
	if err != nil || len(m["stats"].([]any)) != 0 || len(f.calls("docker stats")) != d2 {
		t.Fatalf("%v %v", m, err)
	}
}

func TestTheOverviewCountsStatesHealthUseAndDisk(t *testing.T) {
	f, d := statsFx(t)
	d.add("a", true, true)
	d.add("b", true, true)
	d.add("c", true, false)
	d.setState("b", "paused", true)
	d.c["a"]["State"].(map[string]any)["Health"] = map[string]any{"Status": "unhealthy"}
	m, err := f.call("container.overview", map[string]any{"engine": "docker"})
	if err != nil {
		t.Fatal(err)
	}
	want := map[string]float64{"total": 3, "running": 1, "paused": 1, "stopped": 1, "unhealthy": 1, "restarting": 0}
	for k, v := range want {
		if m[k] != v {
			t.Errorf("%s = %v, want %v", k, m[k], v)
		}
	}
	if m["cpu_percent"].(float64) != 12.5 || m["mem_bytes"].(float64) != 904*1024 {
		t.Fatalf("use: %v", m)
	}
	disk := m["disk"].([]any)
	if len(disk) != 2 || disk[0].(map[string]any)["size_bytes"].(float64) != 1.5e9 || disk[0].(map[string]any)["reclaimable_bytes"].(float64) != 1.2e9 || disk[0].(map[string]any)["count"].(float64) != 5 {
		t.Fatalf("disk: %v", disk)
	}
	if rt := m["runtime"].(map[string]any); rt["engine"] != "docker" || rt["reachable"] != true {
		t.Fatalf("runtime: %v", rt)
	}
}

func TestTheOverviewOfARuntimeThatDoesNotAnswerIsJustItsStatus(t *testing.T) {
	f := setup(t, false, false)
	m, err := f.call("container.overview", map[string]any{"engine": "docker"})
	if err != nil {
		t.Fatal(err)
	}
	if m["total"] != float64(0) || m["runtime"].(map[string]any)["installed"] != false {
		t.Fatalf("%v", m)
	}
}

func TestLogsCanStartAtAPeriodOrATimeAndNothingElse(t *testing.T) {
	f, d := statsFx(t)
	d.add("up", true, true)
	for _, since := range []string{"10m", "2h", "2026-09-01T12:00:00.123456789Z"} {
		if _, err := f.call("container.logs", map[string]any{"engine": "docker", "name": "up", "tail": 50, "since": since}); err != nil {
			t.Errorf("%s: %v", since, err)
		}
	}
	got := f.calls("docker logs")
	if len(got) != 3 || !strings.Contains(got[0], "--since 10m -- up") {
		t.Fatalf("%v", got)
	}
	for _, bad := range []string{"yesterday", "10m;id", "-1h", "2026-09-01", "1000000m"} {
		_, err := f.call("container.logs", map[string]any{"engine": "docker", "name": "up", "since": bad})
		if err == nil {
			t.Errorf("%q accepted", bad)
		}
	}
	if len(f.calls("docker logs")) != 3 {
		t.Fatal("a refused period reached the runtime")
	}
}

func TestBytesOfReadsBothUnitFamilies(t *testing.T) {
	for in, want := range map[string]int64{"0B": 0, "904KiB": 904 * 1024, "7.803MB": 7803000, "1.5 GiB": int64(1.5 * (1 << 30)), "2kB": 2000, "x": 0, "": 0, "5furlongs": 0} {
		if got := bytesOf(in); got != want {
			t.Errorf("%q = %d, want %d", in, got, want)
		}
	}
	_ = errors.New
}
