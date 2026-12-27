package containers

import (
	"os"
	"path/filepath"
	"testing"
)

func TestBackupSpaceRetentionAndOwnership(t *testing.T) {
	f, _ := tenantFx(t)
	env := f.h.Env
	n := 0
	keep := func(app, owner, kind string, mb int64, scheduled int, caps []BackupCap) error {
		n++
		os.MkdirAll(appBackupDir(env, app), 0o700)
		b := AppBackup{App: app, Kind: kind, Owner: owner, Bytes: mb << 20, File: "20260101-0000" + string(rune('0'+n/10)) + string(rune('0'+n%10)) + "-abcd-" + kind + ".tar.gz"}
		tmp := filepath.Join(appBackupDir(env, app), b.File+".part")
		os.WriteFile(tmp, []byte("x"), 0o600)
		return keepBackup(env, b, tmp, scheduled, caps)
	}
	caps := []BackupCap{{MB: 10, Owners: []string{"7"}}}
	for range 3 {
		if err := keep("shop", "7", backupScheduled, 3, 2, caps); err != nil {
			t.Fatal(err)
		}
	}
	if got := len(ListAppBackups(env, "shop", "7")); got != 2 {
		t.Fatalf("retention kept %d", got)
	}
	if err := keep("blog", "7", backupManual, 4, 0, caps); err != nil {
		t.Fatal(err) // 6 + 4 fits exactly
	}
	if err := keep("blog", "7", backupManual, 1, 0, caps); err == nil {
		t.Fatal("over the plan")
	}
	// A scheduled copy that replaces one still fits, and safety copies are not counted.
	if err := keep("shop", "7", backupScheduled, 3, 2, caps); err != nil {
		t.Fatal(err)
	}
	for range 2 {
		if err := keep("shop", "7", backupPreUpdate, 50, 1, nil); err != nil {
			t.Fatal(err)
		}
	}
	if got := len(ListAppBackups(env, "shop", "")); got != 3 {
		t.Fatalf("one safety copy of a kind: %d", got)
	}
	if got := ListAppBackups(env, "shop", "8"); len(got) != 0 {
		t.Fatalf("another account sees %v", got)
	}
	file := ListAppBackups(env, "shop", "7")[0].File
	if err := RemoveAppBackup(env, "shop", "8", file); err == nil {
		t.Fatal("another account removed a backup")
	}
	if _, err := openAppBackup(env, "shop", "8", file); err == nil {
		t.Fatal("another account opened a backup")
	}
	if err := RemoveAppBackup(env, "shop", "7", file); err != nil {
		t.Fatal(err)
	}
}
