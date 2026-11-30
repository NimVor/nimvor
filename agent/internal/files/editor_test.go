package files

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func writeFile(t *testing.T, p, c string) {
	t.Helper()
	os.MkdirAll(filepath.Dir(p), 0o755)
	if err := os.WriteFile(p, []byte(c), 0o644); err != nil {
		t.Fatal(err)
	}
}

func TestHistoryKeepsThePreviousContentAndRestoresIt(t *testing.T) {
	_, r, root := setup(t)
	p := filepath.Join(root, "public_html/a.php")
	writeFile(t, p, "v1")
	for _, c := range []string{"v2", "v3"} {
		if _, err := do(t, r, "files.write", map[string]any{"path": "public_html/a.php", "content": c}); err != nil {
			t.Fatal(err)
		}
	}
	res, err := do(t, r, "files.history_list", map[string]any{"path": "public_html/a.php"})
	if err != nil {
		t.Fatal(err)
	}
	vs := res.(map[string]any)["versions"].([]Version)
	if len(vs) != 2 {
		t.Fatalf("two earlier versions expected: %+v", vs)
	}
	old, err := do(t, r, "files.history_read", map[string]any{"path": "public_html/a.php", "id": vs[1].ID})
	if err != nil || old.(*HistoryContent).Content != "v1" {
		t.Fatalf("the oldest version is v1: %+v %v", old, err)
	}
	if _, err := do(t, r, "files.history_restore", map[string]any{"path": "public_html/a.php", "id": vs[1].ID}); err != nil {
		t.Fatal(err)
	}
	if b, _ := os.ReadFile(p); string(b) != "v1" {
		t.Errorf("restored: %q", b)
	}
	// The restore itself kept v3, so it can be undone.
	res, _ = do(t, r, "files.history_list", map[string]any{"path": "public_html/a.php"})
	var contents []string
	for _, v := range res.(map[string]any)["versions"].([]Version) {
		c, _ := do(t, r, "files.history_read", map[string]any{"path": "public_html/a.php", "id": v.ID})
		contents = append(contents, c.(*HistoryContent).Content)
	}
	if strings.Join(contents, ",") != "v3,v2,v1" {
		t.Errorf("versions after the restore: %v", contents)
	}
	// Versions are private to the account and invisible to the file manager.
	list, _ := do(t, r, "files.list", map[string]any{"path": ""})
	for _, e := range list.([]Entry) {
		if strings.HasPrefix(e.Name, ".nimvor-") {
			t.Errorf("the history folder is listed: %s", e.Name)
		}
	}
	if _, err := do(t, r, "files.read", map[string]any{"path": ".nimvor-history/x/1.v"}); err == nil {
		t.Error("the history folder can be read through the file manager")
	}
}

func TestHistoryRetentionByCountAndNothingKeptTwice(t *testing.T) {
	_, r, root := setup(t)
	p := filepath.Join(root, "public_html/b.txt")
	writeFile(t, p, "0")
	for i := 1; i <= 6; i++ {
		do(t, r, "files.write", map[string]any{"path": "public_html/b.txt", "content": strings.Repeat("x", i), "history_keep": 3})
	}
	// Writing identical content again does not add a version.
	do(t, r, "files.write", map[string]any{"path": "public_html/b.txt", "content": strings.Repeat("x", 6), "history_keep": 3})
	res, _ := do(t, r, "files.history_list", map[string]any{"path": "public_html/b.txt"})
	if n := len(res.(map[string]any)["versions"].([]Version)); n != 3 {
		t.Errorf("3 versions kept, got %d", n)
	}
}

func TestHistoryRetentionByAge(t *testing.T) {
	site, root := openSite(t)
	writeFile(t, filepath.Join(root, "public_html/c.txt"), "now")
	old := time.Now().Add(-10 * 24 * time.Hour)
	// Two kept copies, one 10 days old and one a day old; the newest is always kept.
	for _, at := range []time.Time{old, time.Now().Add(-24 * time.Hour)} {
		writeFile(t, filepath.Join(root, "public_html/c.txt"), at.String())
		if _, err := site.snapshot("public_html/c.txt", Retention{Keep: 10, Days: 7}, at); err != nil {
			t.Fatal(err)
		}
	}
	writeFile(t, filepath.Join(root, "public_html/c.txt"), "latest")
	site.snapshot("public_html/c.txt", Retention{Keep: 10, Days: 7}, time.Now())
	vs, _ := site.History("public_html/c.txt")
	if len(vs) != 2 {
		t.Errorf("the 10 day old version is dropped: %+v", vs)
	}
}

func TestHistoryRefusesOtherPathsAndBadIDs(t *testing.T) {
	_, r, _ := setup(t)
	for _, c := range []map[string]any{
		{"path": "../../etc/passwd"}, {"path": "public_html/../../x"}, {"path": ".nimvor-history/a"}, {"path": ""},
	} {
		if _, err := do(t, r, "files.history_list", c); err == nil {
			t.Errorf("accepted %v", c)
		}
	}
	for _, id := range []string{"../1", "abc", "1", "12345678901/../../x"} {
		if _, err := do(t, r, "files.history_read", map[string]any{"path": "public_html/index.php", "id": id}); err == nil {
			t.Errorf("accepted id %q", id)
		}
	}
}

func TestGrepFindsLinesWithFiltersAndSkipsWhatItShould(t *testing.T) {
	_, r, root := setup(t)
	writeFile(t, filepath.Join(root, "public_html/app/a.php"), "<?php\n$x = 'Needle';\n// needle again\n")
	writeFile(t, filepath.Join(root, "public_html/app/b.js"), "var needle = 1;")
	writeFile(t, filepath.Join(root, "public_html/vendor/lib/c.php"), "needle in vendor")
	writeFile(t, filepath.Join(root, "public_html/bin.dat"), "needle\x00binary")
	os.Symlink(filepath.Join(root, "public_html/app"), filepath.Join(root, "public_html/linked"))
	find := func(extra map[string]any) *GrepResult {
		p := map[string]any{"path": "public_html", "query": "needle"}
		for k, v := range extra {
			p[k] = v
		}
		res, err := do(t, r, "files.grep", p)
		if err != nil {
			t.Fatal(err)
		}
		return res.(*GrepResult)
	}
	g := find(nil)
	paths := []string{}
	for _, f := range g.Files {
		paths = append(paths, f.Path)
	}
	if strings.Join(paths, ",") != "public_html/app/a.php,public_html/app/b.js" {
		t.Errorf("case-insensitive, vendor and binary and symlinks skipped: %v", paths)
	}
	if g.Files[0].Count != 2 || g.Files[0].Matches[0].Line != 2 {
		t.Errorf("both lines of a.php: %+v", g.Files[0])
	}
	if g := find(map[string]any{"case": true}); g.Total != 2 {
		t.Errorf("case-sensitive needle: %d", g.Total)
	}
	if g := find(map[string]any{"include": []string{".php"}}); len(g.Files) != 1 {
		t.Errorf("extension filter: %+v", g.Files)
	}
	if g := find(map[string]any{"exclude": []string{}, "include": []string{"*.php"}}); len(g.Files) != 2 {
		t.Errorf("no exclusions searches vendor too: %+v", g.Files)
	}
	if g := find(map[string]any{"query": `n[e]+dle\b`, "regex": true}); g.Total != 3 {
		t.Errorf("regular expression: %d", g.Total)
	}
	if g := find(map[string]any{"query": "needl", "word": true}); g.Total != 0 {
		t.Errorf("whole words only: %d", g.Total)
	}
	if _, err := do(t, r, "files.grep", map[string]any{"path": "public_html", "query": "(", "regex": true}); err == nil {
		t.Error("an invalid regular expression is refused")
	}
	for _, p := range []string{"../../etc", "/etc", "public_html/etc-link"} {
		g, err := do(t, r, "files.grep", map[string]any{"path": p, "query": "root"})
		if err == nil && len(g.(*GrepResult).Files) > 0 {
			t.Errorf("searched outside the website through %q: %+v", p, g)
		}
	}
}

func TestReplacePreviewsAppliesAndKeepsAVersion(t *testing.T) {
	_, r, root := setup(t)
	a := filepath.Join(root, "public_html/app/a.php")
	b := filepath.Join(root, "public_html/app/b.php")
	writeFile(t, a, "foo foo\nbar")
	writeFile(t, b, "foo")
	os.Chmod(b, 0o600)
	q := map[string]any{"path": "public_html", "query": "foo", "replacement": "baz$1"}
	res, err := do(t, r, "files.replace", q)
	if err != nil {
		t.Fatal(err)
	}
	if g := res.(*GrepResult); g.Total != 3 || len(g.Files) != 2 {
		t.Fatalf("preview: %+v", g)
	}
	if c, _ := os.ReadFile(a); string(c) != "foo foo\nbar" {
		t.Fatal("the preview changed a file")
	}
	q["apply"] = true
	q["selected"] = []string{"public_html/app/a.php"}
	res, _ = do(t, r, "files.replace", q)
	if g := res.(*GrepResult); len(g.Files) != 1 || !g.Files[0].Replaced {
		t.Fatalf("apply: %+v", g)
	}
	if c, _ := os.ReadFile(a); string(c) != "baz$1 baz$1\nbar" {
		t.Errorf("a literal replacement: %q", c)
	}
	if c, _ := os.ReadFile(b); string(c) != "foo" {
		t.Errorf("an unselected file was changed: %q", c)
	}
	vs, _ := do(t, r, "files.history_list", map[string]any{"path": "public_html/app/a.php"})
	if len(vs.(map[string]any)["versions"].([]Version)) != 1 {
		t.Error("the replaced file was not kept as a version")
	}
	// Regex replacement with a group, keeping the file's permissions.
	do(t, r, "files.replace", map[string]any{"path": "public_html/app/b.php", "query": "(f)oo", "regex": true, "replacement": "${1}ar", "apply": true})
	if c, _ := os.ReadFile(b); string(c) != "far" {
		t.Errorf("group replacement: %q", c)
	}
	if info, _ := os.Stat(b); info.Mode().Perm() != 0o600 {
		t.Errorf("permissions changed: %v", info.Mode().Perm())
	}
}

func TestParseLint(t *testing.T) {
	out := "PHP Parse error:  syntax error, unexpected token \"}\" in Standard input code on line 7\nParse error: syntax error, unexpected token \"}\" in Standard input code on line 7\nErrors parsing Standard input code\n"
	got := ParseLint(out)
	if len(got) != 1 || got[0].Line != 7 || got[0].Severity != "error" || !strings.Contains(got[0].Message, "unexpected token") {
		t.Errorf("%+v", got)
	}
	w := ParseLint("Deprecated: Optional parameter $a declared before required parameter $b is implicitly treated as a required parameter in Standard input code on line 3\n")
	if len(w) != 1 || w[0].Severity != "deprecated" || w[0].Line != 3 {
		t.Errorf("%+v", w)
	}
	if n := ParseLint("No syntax errors detected in Standard input code\n"); len(n) != 0 {
		t.Errorf("%+v", n)
	}
}

func TestLintRefusesBadVersionsAndMissingPHPAndNeverRunsCode(t *testing.T) {
	_, r, _ := setup(t)
	for _, v := range []string{"", "8", "8.3; rm -rf /", "../8.3", "php8.3"} {
		if _, err := do(t, r, "files.lint", map[string]any{"php_version": v, "content": "<?php"}); err == nil {
			t.Errorf("accepted version %q", v)
		}
	}
	// Files owned by root (here: the test's own uid, when the tests run as root) are never checked: the command only runs
	// as a regular account. Run as an ordinary user the files belong to one, so there is nothing to refuse.
	if os.Getuid() == 0 {
		if _, err := do(t, r, "files.lint", map[string]any{"php_version": "8.3", "content": "<?php"}); err == nil || !strings.Contains(err.Error(), "own account") {
			t.Errorf("never as root: %v", err)
		}
	}
	if _, err := do(t, r, "files.lint", map[string]any{"php_version": "8.3", "content": strings.Repeat("a", maxLintBytes+1)}); err == nil {
		t.Error("an oversized buffer is refused")
	}
}
