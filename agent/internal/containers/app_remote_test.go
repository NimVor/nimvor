package containers

import (
	"context"
	"io"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/backup"
)

func storage(t *testing.T, f *fx, id string, keep int) RemoteTarget {
	t.Helper()
	r := &backup.Remote{Type: "local", Path: "/backup/" + id}
	dir, err := f.h.Env.Root.Path(r.Path)
	if err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(dir, 0o700); err != nil {
		t.Fatal(err)
	}
	target := RemoteTarget{ID: id, Name: "disk " + id, Remote: r, Keep: keep}
	if err := target.check(); err != nil {
		t.Fatal(err)
	}
	return target
}

func localBackup(t *testing.T, f *fx, app, owner, stamp, content string) AppBackup {
	t.Helper()
	env := f.h.Env
	os.MkdirAll(appBackupDir(env, app), 0o700)
	b := AppBackup{App: app, Kind: backupManual, Owner: owner, File: stamp + "-abcd-manual.tar.gz", Meta: map[string]string{"template": "gitea"}}
	p := filepath.Join(appBackupDir(env, app), b.File)
	if err := os.WriteFile(p, []byte(content), 0o600); err != nil {
		t.Fatal(err)
	}
	b.SHA256, b.Bytes, _ = sumFile(p)
	if err := writeRecord(env, b); err != nil {
		t.Fatal(err)
	}
	return b
}

func TestCopiesAreEncryptedCheckedListedAndBroughtBack(t *testing.T) {
	f, _ := tenantFx(t)
	env, ctx := f.h.Env, context.Background()
	s := storage(t, f, "1", 2)
	secret := strings.Repeat("customer data ", 20000)
	b := localBackup(t, f, "shop", "7", "20260101-000001", secret)
	got, err := PushBackup(ctx, env, "shop", "7", b.File, []RemoteTarget{s}, io.Discard)
	if err != nil {
		t.Fatal(err)
	}
	if len(got.Copies) != 1 || got.Copies[0].Error != "" || got.Copies[0].ID != "1" {
		t.Fatalf("%+v", got.Copies)
	}
	dir, _ := env.Root.Path("/backup/1/apps")
	stored, _ := os.ReadDir(dir)
	if len(stored) != 2 {
		t.Fatalf("an archive and a record: %v", stored)
	}
	for _, e := range stored {
		raw, _ := os.ReadFile(filepath.Join(dir, e.Name()))
		if !backup.IsEncrypted(raw) || strings.Contains(string(raw), "customer data") || strings.Contains(string(raw), "gitea") {
			t.Fatalf("%s is readable", e.Name())
		}
	}

	// The server's copy is lost: the storage still has it, for its owner only.
	deleteAppBackup(env, "shop", b.File)
	list, unreadable, err := RemoteBackups(ctx, env, s, "shop", "7")
	if err != nil || unreadable != 0 || len(list) != 1 || list[0].Meta["template"] != "gitea" {
		t.Fatal(list, unreadable, err)
	}
	if other, _, _ := RemoteBackups(ctx, env, s, "shop", "8"); len(other) != 0 {
		t.Fatalf("another account sees %v", other)
	}
	if _, err := FetchBackup(ctx, env, s, "shop", "8", b.File, io.Discard); err == nil {
		t.Fatal("another account fetched the copy")
	}
	back, err := FetchBackup(ctx, env, s, "shop", "7", b.File, io.Discard)
	if err != nil || !back.Fetched {
		t.Fatal(back, err)
	}
	raw, _ := os.ReadFile(filepath.Join(appBackupDir(env, "shop"), b.File))
	if string(raw) != secret {
		t.Fatal("not the same bytes")
	}

	// A copy that was tampered with is refused and leaves nothing behind.
	deleteAppBackup(env, "shop", b.File)
	enc := filepath.Join(dir, "shop__"+b.File+remoteData)
	raw, _ = os.ReadFile(enc)
	raw[len(raw)/2] ^= 1
	os.WriteFile(enc, raw, 0o600)
	retryWait = time.Millisecond
	if _, err := FetchBackup(ctx, env, s, "shop", "7", b.File, io.Discard); err == nil {
		t.Fatal("a changed copy was accepted")
	}
	if left, _ := os.ReadDir(appBackupDir(env, "shop")); len(left) != 0 {
		t.Fatalf("left behind: %v", left)
	}

	if err := removeOwnCopy(ctx, env, s, "shop", "8", b.File); err == nil {
		t.Fatal("another account removed a copy")
	}
	if err := removeOwnCopy(ctx, env, s, "shop", "7", b.File); err != nil {
		t.Fatal(err)
	}
	if stored, _ := os.ReadDir(dir); len(stored) != 0 {
		t.Fatalf("%v", stored)
	}
}

func TestAStorageKeepsOnlyTheNewestAndAFailingOneIsReported(t *testing.T) {
	f, _ := tenantFx(t)
	env, ctx := f.h.Env, context.Background()
	retryWait = time.Millisecond
	s := storage(t, f, "1", 2)
	gone := RemoteTarget{ID: "2", Name: "unplugged", Remote: &backup.Remote{Type: "local", Path: "/mnt/absent"}}
	var last AppBackup
	for _, stamp := range []string{"20260101-000001", "20260101-000002", "20260101-000003"} {
		b := localBackup(t, f, "shop", "7", stamp, stamp)
		var err error
		last, err = PushBackup(ctx, env, "shop", "7", b.File, []RemoteTarget{gone, s}, io.Discard)
		if err == nil || !strings.Contains(err.Error(), "unplugged") {
			t.Fatal("the storage that could not be written was not reported:", err)
		}
	}
	list, _, err := RemoteBackups(ctx, env, s, "", "")
	if err != nil || len(list) != 2 || list[0].File != last.File {
		t.Fatal(list, err)
	}
	// The result is in the local record, and a second try replaces it.
	kept := ListAppBackups(env, "shop", "7")[0]
	if len(kept.Copies) != 2 || kept.Copies[0].Error == "" || kept.Copies[1].Error != "" {
		t.Fatalf("%+v", kept.Copies)
	}
	again, err := PushBackup(ctx, env, "shop", "7", kept.File, []RemoteTarget{s}, io.Discard)
	if err != nil || len(again.Copies) != 2 {
		t.Fatal(again.Copies, err)
	}
}

func TestRecoveryCreatesAnApplicationThisServerDoesNotHave(t *testing.T) {
	f, _ := tenantFx(t)
	env, ctx := f.h.Env, context.Background()
	s := storage(t, f, "1", 0)
	if msg, err := deploy(t, f, "shop", "7", small); err != nil || msg != "" {
		t.Fatal(msg, err)
	}
	b, err := BackupApp(ctx, env, "shop", "7", backupManual, 0, []BackupCap{{MB: 100, Owners: []string{"7"}}}, io.Discard)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := PushBackup(ctx, env, "shop", "7", b.File, []RemoteTarget{s}, io.Discard); err != nil {
		t.Fatal(err)
	}
	if _, err := RecoverApp(ctx, env, s, "shop", b.File, "9", TenantLimits{CPUPercent: 50, MemoryMB: 256}, io.Discard); err == nil {
		t.Fatal("recovered over an application that exists")
	}
	// As on a new server: neither the application nor its backups are here.
	os.RemoveAll(realPath(env, projectDir("shop")))
	os.RemoveAll(appBackupDir(env, "shop"))
	if _, err := RecoverApp(ctx, env, s, "shop", b.File, "9", TenantLimits{CPUPercent: 50, MemoryMB: 256}, io.Discard); err != nil {
		t.Fatal(err)
	}
	m, err := readTenant(env, "shop")
	if err != nil || m == nil || m.Owner != "9" || m.Limits.MemoryMB != 256 {
		t.Fatalf("%+v %v", m, err)
	}
	if got := ListAppBackups(env, "shop", "9"); len(got) != 1 {
		t.Fatalf("the backup did not follow: %v", got)
	}
}
