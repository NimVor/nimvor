//go:build realhost

package recovery

import (
	"context"
	"os"
	"syscall"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/testhost"
)

func stepClock(d time.Duration) error {
	t := time.Now().Add(d)
	tv := syscall.NsecToTimeval(t.UnixNano())
	return syscall.Settimeofday(&tv)
}

// A real step of the wall clock while the kernel's monotonic clock goes on, which is what a suspend looks like to a
// process, is noticed as a resume by the real watcher loop; stepping the clock back is not. The clock is put back.
func TestRealClockStepLooksLikeAResume(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("needs root")
	}
	if err := stepClock(0); err != nil {
		t.Skipf("the clock cannot be set here: %v", err)
	}
	h := testhost.New(t)
	theMu.Lock()
	the = nil
	theMu.Unlock()
	w := For(h.Env)
	old := tickEvery
	tickEvery = 50 * time.Millisecond
	defer func() { tickEvery = old }()
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	done := make(chan struct{})
	go func() { w.Run(ctx); close(done) }()

	step := 40 * time.Second
	stepped := false
	defer func() {
		if stepped {
			stepClock(-step)
		}
	}()
	time.Sleep(300 * time.Millisecond) // a few normal ticks
	w.mu.Lock()
	if w.st.Resumes != 0 {
		w.mu.Unlock()
		t.Fatal("a resume was noticed without a clock step")
	}
	w.mu.Unlock()
	if err := stepClock(step); err != nil {
		t.Skipf("cannot step the clock: %v", err)
	}
	stepped = true
	deadline := time.Now().Add(3 * time.Second)
	for time.Now().Before(deadline) {
		w.mu.Lock()
		n := w.st.Resumes
		w.mu.Unlock()
		if n == 1 {
			break
		}
		time.Sleep(50 * time.Millisecond)
	}
	stepClock(-step)
	stepped = false
	w.mu.Lock()
	n := w.st.Resumes
	w.mu.Unlock()
	if n != 1 {
		t.Fatalf("the clock step was not noticed as a resume (resumes: %d)", n)
	}
	time.Sleep(400 * time.Millisecond)
	w.mu.Lock()
	n = w.st.Resumes
	w.mu.Unlock()
	if n != 1 {
		t.Fatalf("stepping the clock back counted as a resume (resumes: %d)", n)
	}
	cancel()
	<-done
}
