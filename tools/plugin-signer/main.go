package main

import (
	"crypto/ed25519"
	"crypto/rand"
	"embed"
	"encoding/hex"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"io/fs"
	"net"
	"net/http"
	"net/url"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"strings"
	"sync"
	"time"
)

//go:embed web
var webFiles embed.FS

// version is set at build time (-X main.version=...).
var version = "dev"

type settings struct {
	Site    string `json:"site"`
	KeyPath string `json:"keyPath"`
}

// app holds what the window needs between requests. The signer token lives in memory only.
type app struct {
	session string // random value the browser must present (cookie), so no other page or program can drive this one
	mu      sync.Mutex
	client  *Client
	loaded  []Checked
	cfgPath string
	cfg     settings
}

func newApp(cfgPath string) *app {
	b := make([]byte, 24)
	_, _ = rand.Read(b)
	a := &app{session: hex.EncodeToString(b), cfgPath: cfgPath, cfg: settings{Site: "https://nimvor.com"}}
	if cfgPath != "" {
		if raw, err := os.ReadFile(cfgPath); err == nil {
			_ = json.Unmarshal(raw, &a.cfg)
		}
	}
	return a
}

func (a *app) save() {
	if a.cfgPath == "" {
		return
	}
	_ = os.MkdirAll(filepath.Dir(a.cfgPath), 0o700)
	raw, _ := json.Marshal(a.cfg)
	_ = os.WriteFile(a.cfgPath, raw, 0o600)
}

func writeJSON(w http.ResponseWriter, code int, v any) {
	w.Header().Set("Content-Type", "application/json")
	w.Header().Set("Cache-Control", "no-store")
	w.WriteHeader(code)
	_ = json.NewEncoder(w).Encode(v)
}

func fail(w http.ResponseWriter, code int, msg string) {
	writeJSON(w, code, map[string]string{"error": msg})
}

func (a *app) authorised(r *http.Request) bool {
	c, err := r.Cookie("nvs")
	return err == nil && ConstantEqual(c.Value, a.session)
}

// handler guards every request: this computer's own address only, the session cookie, and for changes the same origin.
func (a *app) handler() http.Handler {
	sub, _ := fs.Sub(webFiles, "web")
	static := http.FileServer(http.FS(sub))
	mux := http.NewServeMux()
	mux.HandleFunc("/api/config", a.apiConfig)
	mux.HandleFunc("/api/load", a.apiLoad)
	mux.HandleFunc("/api/archive", a.apiArchive)
	mux.HandleFunc("/api/sign", a.apiSign)
	mux.Handle("/", static)
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if !hostOK(r.Host) {
			http.Error(w, "forbidden", http.StatusForbidden)
			return
		}
		h := w.Header()
		h.Set("Content-Security-Policy", "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'")
		h.Set("X-Content-Type-Options", "nosniff")
		h.Set("Referrer-Policy", "no-referrer")
		if t := r.URL.Query().Get("t"); t != "" && r.URL.Path == "/" {
			if ConstantEqual(t, a.session) {
				http.SetCookie(w, &http.Cookie{Name: "nvs", Value: a.session, Path: "/", HttpOnly: true, SameSite: http.SameSiteStrictMode})
				http.Redirect(w, r, "/", http.StatusSeeOther)
				return
			}
		}
		if strings.HasPrefix(r.URL.Path, "/api/") {
			if !a.authorised(r) {
				fail(w, http.StatusForbidden, "Open the address the program printed in the terminal.")
				return
			}
			if r.Method == http.MethodPost {
				if o := r.Header.Get("Origin"); o != "" {
					if u, err := url.Parse(o); err != nil || u.Host != r.Host {
						fail(w, http.StatusForbidden, "wrong origin")
						return
					}
				}
				if !strings.HasPrefix(r.Header.Get("Content-Type"), "application/json") {
					fail(w, http.StatusUnsupportedMediaType, "JSON only")
					return
				}
			}
		} else if r.URL.Path == "/" && !a.authorised(r) {
			http.Error(w, "Open the address the program printed in the terminal (it contains a one-time code).", http.StatusForbidden)
			return
		}
		mux.ServeHTTP(w, r)
	})
}

func (a *app) apiConfig(w http.ResponseWriter, r *http.Request) {
	a.mu.Lock()
	defer a.mu.Unlock()
	writeJSON(w, 200, map[string]any{"site": a.cfg.Site, "keyPath": a.cfg.KeyPath, "tokenFromEnvironment": len(os.Getenv("PLUGIN_SIGNER_TOKEN")) >= 32, "version": version})
}

func readKey(path string) (ed25519.PrivateKey, error) {
	path = strings.TrimSpace(path)
	if path == "" {
		return nil, errors.New("enter the path of your secret key file")
	}
	raw, err := os.ReadFile(path)
	if err != nil {
		return nil, fmt.Errorf("the secret key file could not be read: %w", err)
	}
	return LoadKey(raw)
}

func (a *app) apiLoad(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		fail(w, 405, "POST only")
		return
	}
	var in struct{ Site, Token, KeyPath string }
	if json.NewDecoder(io.LimitReader(r.Body, 1<<16)).Decode(&in) != nil {
		fail(w, 400, "bad request")
		return
	}
	site, err := CleanSite(in.Site)
	if err != nil {
		fail(w, 400, err.Error())
		return
	}
	token := strings.TrimSpace(in.Token)
	if token == "" {
		token = os.Getenv("PLUGIN_SIGNER_TOKEN")
	}
	if len(token) < 32 {
		fail(w, 400, "Enter the signer token (PLUGIN_SIGNER_TOKEN of the site, at least 32 characters).")
		return
	}
	key, err := readKey(in.KeyPath)
	if err != nil {
		fail(w, 400, err.Error())
		return
	}
	c := &Client{Site: site, Token: token}
	list, err := c.Approved()
	if err != nil {
		fail(w, 502, err.Error())
		return
	}
	a.mu.Lock()
	a.client, a.loaded = c, list
	a.cfg = settings{Site: site, KeyPath: strings.TrimSpace(in.KeyPath)}
	a.save()
	a.mu.Unlock()
	pub := hex.EncodeToString(key.Public().(ed25519.PublicKey))
	writeJSON(w, 200, map[string]any{"plugins": list, "publicKey": pub})
}

func (a *app) apiArchive(w http.ResponseWriter, r *http.Request) {
	a.mu.Lock()
	defer a.mu.Unlock()
	for _, c := range a.loaded {
		if c.Name+"@"+c.Version == r.URL.Query().Get("p") {
			w.Header().Set("Content-Type", "application/gzip")
			w.Header().Set("Content-Disposition", `attachment; filename="`+SafeFile(c.Plugin)+`"`)
			_, _ = w.Write(c.Bytes)
			return
		}
	}
	fail(w, 404, "That plugin is not loaded.")
}

func (a *app) apiSign(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		fail(w, 405, "POST only")
		return
	}
	var in struct{ Confirm string }
	if json.NewDecoder(io.LimitReader(r.Body, 1<<12)).Decode(&in) != nil || strings.TrimSpace(in.Confirm) != "yes" {
		fail(w, 400, `Type "yes" to confirm. Nothing was signed.`)
		return
	}
	a.mu.Lock()
	defer a.mu.Unlock()
	if a.client == nil || len(a.loaded) == 0 {
		fail(w, 400, "Load the approved plugins first, and check them.")
		return
	}
	key, err := readKey(a.cfg.KeyPath)
	if err != nil {
		fail(w, 400, err.Error())
		return
	}
	catalog, err := BuildCatalog(a.loaded)
	if err != nil {
		fail(w, 500, err.Error())
		return
	}
	if err := a.client.Publish(catalog, Sign(key, catalog)); err != nil {
		fail(w, 502, err.Error())
		return
	}
	writeJSON(w, 200, map[string]any{"ok": true, "url": a.client.Site + "/plugins/catalog.json", "count": len(a.loaded)})
}

func openBrowser(u string) {
	var cmd *exec.Cmd
	switch runtime.GOOS {
	case "darwin":
		cmd = exec.Command("open", u)
	case "windows":
		cmd = exec.Command("rundll32", "url.dll,FileProtocolHandler", u)
	default:
		cmd = exec.Command("xdg-open", u)
	}
	_ = cmd.Start()
}

func main() {
	addr := flag.String("addr", "127.0.0.1:0", "address to listen on (this computer only)")
	noBrowser := flag.Bool("no-browser", false, "do not open the browser; print the address only")
	showVersion := flag.Bool("version", false, "print the version and exit")
	flag.Parse()
	if *showVersion {
		fmt.Println("nimvor-plugin-signer", version)
		return
	}
	host, _, err := net.SplitHostPort(*addr)
	if err != nil || (host != "127.0.0.1" && host != "localhost" && host != "::1") {
		fmt.Fprintln(os.Stderr, "The signer only listens on this computer (127.0.0.1).")
		os.Exit(2)
	}
	cfg := ""
	if d, err := os.UserConfigDir(); err == nil {
		cfg = filepath.Join(d, "nimvor-plugin-signer", "settings.json")
	}
	a := newApp(cfg)
	ln, err := net.Listen("tcp", *addr)
	if err != nil {
		fmt.Fprintln(os.Stderr, "Cannot listen:", err)
		os.Exit(1)
	}
	u := "http://" + ln.Addr().String() + "/?t=" + a.session
	fmt.Println("NimVor plugin signer", version)
	fmt.Println("Open this address in your browser (it works for this run only):")
	fmt.Println("  " + u)
	fmt.Println("Press Ctrl+C here to stop. The secret key never leaves this computer.")
	if !*noBrowser {
		openBrowser(u)
	}
	srv := &http.Server{Handler: a.handler(), ReadHeaderTimeout: 10 * time.Second}
	if err := srv.Serve(ln); err != nil && !errors.Is(err, http.ErrServerClosed) {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
}
