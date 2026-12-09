// Package javae2e runs a Java website for real: a real Tomcat, the agent's deploy of a web archive, and a real Nginx in front with the
// configuration NimVor writes for a Java website. It is skipped where Java, Tomcat or Nginx is not installed.
package javae2e

import (
	"archive/zip"
	"bytes"
	"fmt"
	"io"
	"net"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strings"
	"syscall"
	"testing"
	"time"

	"github.com/NimVor/nimvor/agent/internal/sites"
	"github.com/NimVor/nimvor/agent/internal/testhost"
	"github.com/NimVor/nimvor/agent/internal/tomcatmgr"
)

const tomcatHome = "/usr/share/tomcat10"

func freePort(t *testing.T) int {
	t.Helper()
	l, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer l.Close()
	return l.Addr().(*net.TCPAddr).Port
}

func war(t *testing.T, version string) []byte {
	t.Helper()
	var b bytes.Buffer
	z := zip.NewWriter(&b)
	for name, body := range map[string]string{
		"index.jsp":   "Hello from Tomcat " + version + " context=<%= request.getContextPath() %>",
		"session.jsp": `<% session.setAttribute("x", "1"); %>session started`,
	} {
		w, _ := z.Create(name)
		io.WriteString(w, body)
	}
	z.Close()
	return b.Bytes()
}

// startTomcat runs Tomcat from a private base directory laid out like Debian's /var/lib/tomcat10 under base, on 127.0.0.1.
func startTomcat(t *testing.T, base string) int {
	t.Helper()
	if _, err := exec.LookPath("java"); err != nil {
		t.Skip("java is not installed")
	}
	if _, err := os.Stat(tomcatHome + "/bin/catalina.sh"); err != nil {
		t.Skip("Tomcat 10 is not installed")
	}
	catBase := filepath.Join(base, "var/lib/tomcat10")
	for _, d := range []string{"conf", "webapps", "logs", "temp", "work"} {
		os.MkdirAll(filepath.Join(catBase, d), 0o755)
	}
	port := freePort(t)
	for _, f := range []string{"server.xml", "web.xml", "catalina.properties", "context.xml", "logging.properties"} {
		raw, err := os.ReadFile("/etc/tomcat10/" + f)
		if err != nil {
			t.Skipf("Tomcat's configuration is not readable: %v", err)
		}
		if f == "server.xml" {
			raw = regexp.MustCompile(`port="8080"`).ReplaceAll(raw, []byte(fmt.Sprintf(`port="%d"`, port)))
		}
		os.WriteFile(filepath.Join(catBase, "conf", f), raw, 0o644)
	}
	cmd := exec.Command(tomcatHome+"/bin/catalina.sh", "run")
	cmd.Env = append(os.Environ(), "CATALINA_HOME="+tomcatHome, "CATALINA_BASE="+catBase, "CATALINA_TMPDIR="+catBase+"/temp", "JAVA_OPTS=-Djava.awt.headless=true -Xmx256m")
	cmd.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
	logf, _ := os.Create(filepath.Join(base, "tomcat.out"))
	cmd.Stdout, cmd.Stderr = logf, logf
	if err := cmd.Start(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { syscall.Kill(-cmd.Process.Pid, syscall.SIGKILL); cmd.Wait() })
	waitFor(t, 90*time.Second, "Tomcat to listen", func() bool {
		c, err := net.Dial("tcp", fmt.Sprintf("127.0.0.1:%d", port))
		if err == nil {
			c.Close()
		}
		return err == nil
	}, func() string { b, _ := os.ReadFile(filepath.Join(base, "tomcat.out")); return string(b) })
	return port
}

func waitFor(t *testing.T, d time.Duration, what string, ok func() bool, diag func() string) {
	t.Helper()
	end := time.Now().Add(d)
	for time.Now().Before(end) {
		if ok() {
			return
		}
		time.Sleep(300 * time.Millisecond)
	}
	extra := ""
	if diag != nil {
		extra = "\n" + diag()
	}
	t.Fatalf("timed out waiting for %s%s", what, extra)
}

func fetch(port int, host, path string) (int, string, http.Header) {
	req, _ := http.NewRequest("GET", fmt.Sprintf("http://127.0.0.1:%d%s", port, path), nil)
	if host != "" {
		req.Host = host
	}
	resp, err := (&http.Client{Timeout: 10 * time.Second}).Do(req)
	if err != nil {
		return 0, err.Error(), nil
	}
	defer resp.Body.Close()
	b, _ := io.ReadAll(resp.Body)
	return resp.StatusCode, string(b), resp.Header
}

func startNginx(t *testing.T, s sites.Spec) int {
	t.Helper()
	bin, err := exec.LookPath("nginx")
	if err != nil {
		t.Skip("nginx is not installed")
	}
	dir := t.TempDir()
	port := freePort(t)
	if err := s.Normalize("/home/nimvor", dir); err != nil {
		t.Fatal(err)
	}
	site := sites.RenderNginx(s, sites.Layout{LogDir: dir, ACMERoot: dir})
	site = strings.Replace(site, "listen 80;", fmt.Sprintf("listen 127.0.0.1:%d;", port), 1)
	site = strings.Replace(site, "listen [::]:80;", "", 1)
	conf := "daemon off;\npid " + dir + "/n.pid;\nerror_log " + dir + "/e.log;\nevents {}\nhttp {\n access_log off;\n client_body_temp_path " + dir + "/b; proxy_temp_path " + dir + "/p; fastcgi_temp_path " + dir + "/f; uwsgi_temp_path " + dir + "/u; scgi_temp_path " + dir + "/s;\n" + sites.RenderProxyMap() + site + "}\n"
	cf := filepath.Join(dir, "n.conf")
	os.WriteFile(cf, []byte(conf), 0o644)
	if out, err := exec.Command(bin, "-t", "-c", cf, "-p", dir).CombinedOutput(); err != nil {
		t.Fatalf("nginx -t: %s\n%s", out, conf)
	}
	cmd := exec.Command(bin, "-c", cf, "-p", dir)
	if err := cmd.Start(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { cmd.Process.Kill(); cmd.Wait() })
	waitFor(t, 10*time.Second, "Nginx to listen", func() bool {
		c, err := net.Dial("tcp", fmt.Sprintf("127.0.0.1:%d", port))
		if err == nil {
			c.Close()
		}
		return err == nil
	}, nil)
	return port
}

func TestAJavaWebsiteDeploysServesAndIsRemoved(t *testing.T) {
	h := testhost.New(t)
	tomcatPort := startTomcat(t, h.Base)
	siteRoot := filepath.Join(h.Env.Cfg.SitesRoot, "java.test")
	hostWar := filepath.Join(siteRoot, "public_html", "hello.war")
	realWar, _ := h.Env.Root.Path(hostWar)
	os.MkdirAll(filepath.Dir(realWar), 0o755)
	write := func(version string) {
		t.Helper()
		if err := os.WriteFile(realWar, war(t, version), 0o644); err != nil {
			t.Fatal(err)
		}
		if _, err := tomcatmgr.Deploy(h.Env, siteRoot, hostWar, "hello"); err != nil {
			t.Fatalf("deploy %s: %v", version, err)
		}
	}

	// The panel stores a Java website as a proxy to the connector with the context as the path.
	front := startNginx(t, sites.Spec{Domain: "java.test", User: "java", Root: "/home/nimvor/java.test", DocumentRoot: "/home/nimvor/java.test/public_html", Kind: "proxy",
		ProxyPass: fmt.Sprintf("http://127.0.0.1:%d/hello/", tomcatPort), Enabled: true})

	// Before the first deploy there is nothing to show.
	if code, _, _ := fetch(front, "java.test", "/"); code == 200 {
		t.Fatalf("before any deploy the website must not answer 200 (got %d)", code)
	}

	write("v1")
	waitFor(t, 90*time.Second, "the application to answer through Nginx", func() bool {
		code, body, _ := fetch(front, "java.test", "/")
		return code == 200 && strings.Contains(body, "Hello from Tomcat v1")
	}, func() string { b, _ := os.ReadFile(filepath.Join(h.Base, "tomcat.out")); return string(b) })

	// The application is served at the root of the website: Tomcat's own address of it is under /hello/.
	if code, body, _ := fetch(tomcatPort, "", "/hello/"); code != 200 || !strings.Contains(body, "context=/hello") {
		t.Fatalf("Tomcat's own answer: %d %q", code, body)
	}
	// Its session cookie is scoped to the website's root, not to /hello.
	_, _, hdr := fetch(front, "java.test", "/session.jsp")
	cookie := strings.Join(hdr.Values("Set-Cookie"), "; ")
	if !strings.Contains(cookie, "JSESSIONID=") || !strings.Contains(cookie, "Path=/") || strings.Contains(cookie, "Path=/hello") {
		t.Fatalf("the session cookie must be scoped to /: %q", cookie)
	}
	// A path that is not in the application is the application's 404, not another page.
	if code, _, _ := fetch(front, "java.test", "/nothing-here"); code != 404 {
		t.Fatalf("an unknown path should be 404, got %d", code)
	}

	// Deploying again replaces the running version.
	write("v2")
	waitFor(t, 90*time.Second, "the new version", func() bool {
		_, body, _ := fetch(front, "java.test", "/")
		return strings.Contains(body, "Hello from Tomcat v2")
	}, nil)

	// What must be refused never reaches Tomcat's applications.
	webapps, _ := h.Env.Root.Path("/var/lib/tomcat10/webapps")
	other := filepath.Join(h.Env.Cfg.SitesRoot, "other.test")
	otherWar, _ := h.Env.Root.Path(filepath.Join(other, "public_html", "x.war"))
	os.MkdirAll(filepath.Dir(otherWar), 0o755)
	os.WriteFile(otherWar, war(t, "evil"), 0o644)
	if _, err := tomcatmgr.Deploy(h.Env, siteRoot, filepath.Join(other, "public_html", "x.war"), "hello"); err == nil {
		t.Fatal("another website's archive was accepted")
	}
	if _, err := tomcatmgr.Deploy(h.Env, siteRoot, hostWar, "../manager"); err == nil {
		t.Fatal("a context outside the applications folder was accepted")
	}
	if _, err := os.Stat(filepath.Join(webapps, "x.war")); err == nil {
		t.Fatal("a refused archive was copied")
	}

	// Removing the application removes its archive and unpacked folder, and the website stops answering; the owner's own file stays.
	if _, err := tomcatmgr.Undeploy(h.Env, "hello"); err != nil {
		t.Fatal(err)
	}
	waitFor(t, 60*time.Second, "the application to stop answering", func() bool {
		code, _, _ := fetch(front, "java.test", "/")
		return code == 404
	}, nil)
	for _, p := range []string{"hello.war", "hello"} {
		if _, err := os.Stat(filepath.Join(webapps, p)); err == nil {
			t.Fatalf("%s is still in Tomcat's applications", p)
		}
	}
	if _, err := os.Stat(realWar); err != nil {
		t.Fatal("the website's own archive was removed")
	}
}
