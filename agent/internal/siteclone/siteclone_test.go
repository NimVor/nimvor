package siteclone

import (
	"context"
	"encoding/json"
	"io"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/execx"
	"github.com/NimVor/nimvor/agent/internal/testhost"
)

// pipeRunner answers tar like the real one for these tests: the reader writes a few bytes to its output, the writer drains its input. (The
// shared FakeRunner holds a lock while a command runs, so it cannot run the two ends of a pipe at once.)
type pipeRunner struct {
	*execx.FakeRunner
	mu    sync.Mutex
	calls []string
	users []int
	got   []byte
}

func (p *pipeRunner) RunWith(ctx context.Context, id string, o execx.Opts, args ...string) ([]byte, error) {
	if id != "tar" {
		return p.FakeRunner.RunWith(ctx, id, o, args...)
	}
	p.mu.Lock()
	p.calls = append(p.calls, strings.Join(args, " "))
	if o.As != nil {
		p.users = append(p.users, int(o.As.UID))
	} else {
		p.users = append(p.users, 0)
	}
	p.mu.Unlock()
	if o.Stdout != nil {
		o.Stdout.Write([]byte("TAR-BYTES"))
	}
	if o.Stdin != nil {
		b, _ := io.ReadAll(o.Stdin)
		p.mu.Lock()
		p.got = b
		p.mu.Unlock()
	}
	return nil, nil
}

func withPipes(h *testhost.Host) *pipeRunner {
	p := &pipeRunner{FakeRunner: h.Runner}
	h.Env.Runner = p
	return p
}

func site(t *testing.T, h *testhost.Host, domain string, files map[string]string) {
	t.Helper()
	for name, body := range files {
		p := filepath.Join(h.Base, "home/nimvor", domain, "public_html", name)
		os.MkdirAll(filepath.Dir(p), 0o755)
		os.WriteFile(p, []byte(body), 0o644)
	}
	os.MkdirAll(filepath.Join(h.Base, "home/nimvor", domain, "public_html"), 0o755)
}

func call(t *testing.T, h *testhost.Host, body string) (any, error) {
	t.Helper()
	r := actions.NewRegistry(true)
	Register(r, h.Env)
	a, _ := r.Lookup("sites.clone_files")
	return a.Handler(context.Background(), json.RawMessage(body))
}

const req = `{"source":{"domain":"a.test","user":"example","root":"/home/nimvor/a.test","dir":"public_html"},"target":{"domain":"staging.a.test","user":"example","root":"/home/nimvor/staging.a.test","dir":"public_html"},"replace":%s}`

func TestAWebsiteWithDatabaseSettingsInItsFilesIsRefusedAndNothingRuns(t *testing.T) {
	for name, files := range map[string]map[string]string{
		"wordpress": {"wp-config.php": "<?php define('DB_NAME', 'x'); define('DB_PASSWORD', 'y');"},
		"dotenv":    {"app/.env": "APP=1\nDB_HOST=localhost\n"},
		"joomla":    {"configuration.php": "<?php class JConfig { public $password = 'x'; public $dbtype = 'mysqli'; }"},
		"pdo":       {"lib/config.php": "<?php $db = new PDO('mysql:host=localhost;dbname=x', 'u', 'p');"},
	} {
		h := testhost.New(t)
		p := withPipes(h)
		site(t, h, "a.test", files)
		site(t, h, "staging.a.test", nil)
		_, err := call(t, h, strings.Replace(req, "%s", "false", 1))
		if err == nil || !strings.Contains(err.Error(), "database settings") {
			t.Errorf("%s: want a refusal about database settings, got %v", name, err)
		}
		if len(p.calls) != 0 {
			t.Errorf("%s: tar ran for a refused copy: %v", name, p.calls)
		}
	}
}

func TestAPlainWebsiteIsCopiedBetweenTheTwoAccountsAndAnEmptyTargetNeedsNoRestorePoint(t *testing.T) {
	h := testhost.New(t)
	p := withPipes(h)
	site(t, h, "a.test", map[string]string{"index.php": "<?php echo 1;", "config.php": "<?php return ['title' => 'Shop'];"})
	site(t, h, "staging.a.test", nil)
	res, err := call(t, h, strings.Replace(req, "%s", "false", 1))
	if err != nil {
		t.Fatal(err)
	}
	j, _ := h.Env.Jobs.Wait(context.Background(), res.(map[string]any)["job_id"].(string))
	if j.Status != "succeeded" {
		l, _, _ := h.Env.Jobs.Log(j.ID, 0)
		t.Fatalf("%+v\n%s", j, l)
	}
	if len(p.calls) != 2 || !strings.Contains(p.calls[0]+p.calls[1], "-cf - .") || !strings.Contains(p.calls[0]+p.calls[1], "-xf -") {
		t.Fatalf("want one read and one write: %v", p.calls)
	}
	for _, uid := range p.users {
		if uid < 1000 {
			t.Errorf("tar must run as the website account, not uid %d", uid)
		}
	}
	if string(p.got) != "TAR-BYTES" {
		t.Errorf("the target did not receive the source's stream: %q", p.got)
	}
	if m, _ := filepath.Glob(filepath.Join(h.Base, "var/backups/nimvor/clones/staging.a.test/*")); len(m) != 0 {
		t.Errorf("an empty target needs no restore point: %v", m)
	}
}

func TestOverwritingNeedsReplaceAndSavesARestorePointFirst(t *testing.T) {
	h := testhost.New(t)
	withPipes(h)
	site(t, h, "a.test", map[string]string{"index.php": "<?php echo 2;"})
	site(t, h, "staging.a.test", map[string]string{"index.php": "<?php echo 1;"})
	res, err := call(t, h, strings.Replace(req, "%s", "false", 1))
	if err != nil {
		t.Fatal(err)
	}
	j, _ := h.Env.Jobs.Wait(context.Background(), res.(map[string]any)["job_id"].(string))
	if j.Status != "failed" || !strings.Contains(j.Error, "already has files") {
		t.Fatalf("a target with files was not refused: %+v", j)
	}
	res, _ = call(t, h, strings.Replace(req, "%s", "true", 1))
	j, _ = h.Env.Jobs.Wait(context.Background(), res.(map[string]any)["job_id"].(string))
	if j.Status != "succeeded" {
		l, _, _ := h.Env.Jobs.Log(j.ID, 0)
		t.Fatalf("%+v\n%s", j, l)
	}
	m, _ := filepath.Glob(filepath.Join(h.Base, "var/backups/nimvor/clones/staging.a.test/*.tar.gz"))
	if len(m) != 1 {
		t.Errorf("want one restore point, got %v", m)
	}
}

func TestPathsAndNamesAreValidated(t *testing.T) {
	h := testhost.New(t)
	for _, body := range []string{
		`{"source":{"domain":"a.test","user":"example","root":"/etc","dir":"public_html"},"target":{"domain":"b.test","user":"example","root":"/home/nimvor/b.test","dir":"public_html"}}`,
		`{"source":{"domain":"a.test","user":"example","root":"/home/nimvor/a.test","dir":"../../etc"},"target":{"domain":"b.test","user":"example","root":"/home/nimvor/b.test","dir":"public_html"}}`,
		`{"source":{"domain":"a.test","user":"example","root":"/home/nimvor/a.test","dir":"logs"},"target":{"domain":"b.test","user":"example","root":"/home/nimvor/b.test","dir":"public_html"}}`,
		`{"source":{"domain":"a.test","user":"example","root":"/home/nimvor/a.test","dir":"public_html"},"target":{"domain":"a.test","user":"example","root":"/home/nimvor/a.test","dir":"public_html"}}`,
		`{"source":{"domain":"a.test;rm","user":"example","root":"/home/nimvor/a.test","dir":"public_html"},"target":{"domain":"b.test","user":"example","root":"/home/nimvor/b.test","dir":"public_html"}}`,
		`{"source":{"domain":"a.test","user":"root","root":"/home/nimvor/a.test","dir":"public_html"},"target":{"domain":"b.test","user":"example","root":"/home/nimvor/b.test","dir":"public_html"}}`,
	} {
		if _, err := call(t, h, body); err == nil {
			t.Errorf("accepted: %s", body)
		}
	}
}
