package phpmgr

import (
	"fmt"
	"os"
	"path/filepath"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func writeProc(t *testing.T, dir string, pid int, cmd string, ppid, rssKB int) {
	t.Helper()
	d := filepath.Join(dir, fmt.Sprint(pid))
	os.MkdirAll(d, 0o755)
	os.WriteFile(filepath.Join(d, "cmdline"), []byte(cmd+"\x00"), 0o644)
	os.WriteFile(filepath.Join(d, "status"), []byte(fmt.Sprintf("Name:\tphp-fpm8.3\nPPid:\t%d\nVmRSS:\t%d kB\n", ppid, rssKB)), 0o644)
}

func TestDetectFPMCountsOnlyThisVersionsWorkers(t *testing.T) {
	h := testhost.New(t)
	proc := filepath.Join(h.Base, "fakeproc")
	h.Env.Cfg.ProcDir = proc
	os.MkdirAll(proc, 0o755)
	os.WriteFile(filepath.Join(proc, "meminfo"), []byte("MemTotal:        4194304 kB\nMemFree: 1 kB\nMemAvailable: 2 kB\n"), 0o644)
	os.WriteFile(filepath.Join(proc, "cpuinfo"), []byte("processor\t: 0\nprocessor\t: 1\n"), 0o644)
	os.MkdirAll(filepath.Join(h.Base, "etc/php/8.3/fpm/pool.d"), 0o755)
	for _, f := range []string{"nimvor-a.test.conf", "nimvor-b.test.conf", "nimvor-global.conf", "www.conf"} {
		os.WriteFile(filepath.Join(h.Base, "etc/php/8.3/fpm/pool.d", f), nil, 0o644)
	}
	writeProc(t, proc, 100, "php-fpm: master process (/etc/php/8.3/fpm/php-fpm.conf)", 1, 20000)
	writeProc(t, proc, 101, "php-fpm: pool nimvor-a.test", 100, 40*1024)
	writeProc(t, proc, 102, "php-fpm: pool nimvor-b.test", 100, 60*1024)
	writeProc(t, proc, 200, "php-fpm: master process (/etc/php/8.2/fpm/php-fpm.conf)", 1, 20000)
	writeProc(t, proc, 201, "php-fpm: pool nimvor-c.test", 200, 500*1024) // another version: not counted

	d := DetectFPM(h.Env, "8.3")
	if d.MemoryMB != 4096 || d.Cores != 2 || d.Pools != 2 || d.Workers != 2 || d.AvgWorkerMB != 50 || d.LargestWorkerMB != 60 {
		t.Fatalf("%+v", d)
	}
	if d := DetectFPM(h.Env, "7.4"); d.Workers != 0 || d.AvgWorkerMB != 0 {
		t.Fatalf("a version that is not running: %+v", d)
	}
}
