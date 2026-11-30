package files

import (
	"bytes"
	"context"
	"io"
	"io/fs"
	"path"
	"regexp"
	"sort"
	"strings"
	"time"
	"unicode/utf8"

	"github.com/NimVor/nimvor/agent/internal/actions"
)

// Project-wide search and replace. Everything is bounded: files visited, file size, matches, replaced files and time,
// so one search cannot tie the agent up on a site with millions of files. Patterns are Go regular expressions (RE2:
// linear time, no catastrophic backtracking). Only regular, non-binary files under the editable size are searched;
// symlinks are never followed, and the reserved .nimvor- folders are never entered.
const (
	grepMaxFiles    = 50000
	grepMaxMatches  = 1000
	grepMaxPerFile  = 50
	grepMaxLine     = 300
	grepTimeout     = 20 * time.Second
	replaceMaxApply = 500
)

// DefaultExcludes are the folders a search skips unless told otherwise (dependencies, caches, repositories).
var DefaultExcludes = []string{"vendor", "node_modules", "cache", ".git", ".svn", ".hg"}

// Query is what to look for and where.
type Query struct {
	Path     string   `json:"path"`
	Query    string   `json:"query"`
	Regex    bool     `json:"regex"`
	Case     bool     `json:"case"`    // case-sensitive
	Word     bool     `json:"word"`    // whole words
	Include  []string `json:"include"` // file name globs or extensions (".php", "*.js"); empty: every text file
	Exclude  []string `json:"exclude"` // folder names to skip; nil: DefaultExcludes
	Replace  string   `json:"replacement"`
	Selected []string `json:"selected"` // replace only in these files (paths), when set
	Apply    bool     `json:"apply"`
	Retention
}

func (q Query) compile() (*regexp.Regexp, error) {
	if q.Query == "" || len(q.Query) > 500 {
		return nil, actions.InvalidParams("query: 1–500 characters")
	}
	pat := q.Query
	if !q.Regex {
		pat = regexp.QuoteMeta(pat)
	}
	if q.Word {
		pat = `\b(?:` + pat + `)\b`
	}
	if !q.Case {
		pat = "(?i)" + pat
	}
	re, err := regexp.Compile(pat)
	if err != nil {
		return nil, actions.InvalidParams("query: not a valid regular expression (" + err.Error() + ")")
	}
	return re, nil
}

func (q Query) excluded() map[string]bool {
	ex := q.Exclude
	if ex == nil {
		ex = DefaultExcludes
	}
	m := map[string]bool{}
	for _, e := range ex {
		if e = strings.Trim(e, "/ "); e != "" && !strings.ContainsAny(e, "/\x00") {
			m[e] = true
		}
	}
	return m
}

// included reports whether a file name passes the include filters (extensions like ".php" or globs like "*.min.js").
func included(name string, include []string) bool {
	if len(include) == 0 {
		return true
	}
	for _, g := range include {
		g = strings.TrimSpace(g)
		if g == "" {
			continue
		}
		if strings.HasPrefix(g, ".") && !strings.ContainsAny(g, "*?[") {
			if strings.HasSuffix(strings.ToLower(name), strings.ToLower(g)) {
				return true
			}
			continue
		}
		if ok, _ := path.Match(strings.ToLower(g), strings.ToLower(name)); ok {
			return true
		}
	}
	return false
}

// Match is one matching line.
type Match struct {
	Line  int    `json:"line"`
	Text  string `json:"text"`
	Start int    `json:"start"` // first match in Text, in characters
	End   int    `json:"end"`
}

// FileMatches are the matches of one file.
type FileMatches struct {
	Path     string  `json:"path"`
	Count    int     `json:"count"` // all matches in the file (Matches is capped)
	Matches  []Match `json:"matches"`
	Replaced bool    `json:"replaced,omitempty"`
	Error    string  `json:"error,omitempty"`
}

// GrepResult is the outcome of a search or replace.
type GrepResult struct {
	Files     []FileMatches `json:"files"`
	Total     int           `json:"total"`
	Visited   int           `json:"visited"`
	Truncated bool          `json:"truncated"`
}

func trimLine(l string, start, end int) (string, int, int) {
	r := []rune(l)
	if len(r) <= grepMaxLine {
		return l, start, end
	}
	from := 0
	if start > 80 {
		from = start - 80
	}
	to := from + grepMaxLine
	if to > len(r) {
		to = len(r)
	}
	if end > to {
		end = to
	}
	return string(r[from:to]), start - from, end - from
}

// walk calls fn for each regular text-sized file under dir that passes the filters, until fn returns false or a limit
// is hit (then the result is marked truncated).
func (s *Site) walk(ctx context.Context, q Query, fn func(rel string, size int64) bool) (visited int, truncated bool) {
	ex := q.excluded()
	deadline := time.Now().Add(grepTimeout)
	start, err := clean(q.Path)
	if err != nil {
		return 0, false
	}
	var rec func(dir string, depth int) bool
	rec = func(dir string, depth int) bool {
		if depth > 40 {
			return true
		}
		d, err := s.root.Open(dir)
		if err != nil {
			return true
		}
		items, _ := d.ReadDir(-1)
		d.Close()
		// Directory order is whatever the file system gives; results (and which files are reached before a limit) must not depend on it.
		sort.Slice(items, func(i, j int) bool { return items[i].Name() < items[j].Name() })
		for _, it := range items {
			name := it.Name()
			if strings.HasPrefix(name, ".nimvor-") || it.Type()&fs.ModeSymlink != 0 {
				continue
			}
			if ctx.Err() != nil || time.Now().After(deadline) || visited >= grepMaxFiles {
				truncated = true
				return false
			}
			rel := path.Join(dir, name)
			if it.IsDir() {
				if ex[name] {
					continue
				}
				if !rec(rel, depth+1) {
					return false
				}
				continue
			}
			info, err := it.Info()
			if err != nil || !info.Mode().IsRegular() || info.Size() > maxEditable || !included(name, q.Include) {
				continue
			}
			visited++
			if !fn(strings.TrimPrefix(rel, "./"), info.Size()) {
				return false
			}
		}
		return true
	}
	// A single file is searched as it is.
	if info, err := s.root.Lstat(start); err == nil && info.Mode().IsRegular() {
		if info.Size() <= maxEditable {
			visited = 1
			fn(strings.TrimPrefix(start, "./"), info.Size())
		}
		return visited, false
	}
	rec(start, 0)
	return visited, truncated
}

func (s *Site) readText(rel string) ([]byte, bool) {
	f, err := s.root.Open(rel)
	if err != nil {
		return nil, false
	}
	defer f.Close()
	b, err := io.ReadAll(io.LimitReader(f, maxEditable+1))
	if err != nil || len(b) > maxEditable || !utf8.Valid(b) || bytes.IndexByte(b, 0) >= 0 {
		return nil, false
	}
	return b, true
}

// Grep finds the lines matching the query in the files under q.Path.
func (s *Site) Grep(ctx context.Context, q Query) (*GrepResult, error) {
	re, err := q.compile()
	if err != nil {
		return nil, err
	}
	res := &GrepResult{Files: []FileMatches{}}
	res.Visited, res.Truncated = s.walk(ctx, q, func(rel string, _ int64) bool {
		b, ok := s.readText(rel)
		if !ok {
			return true
		}
		fm := FileMatches{Path: rel, Matches: []Match{}}
		for i, line := range strings.Split(string(b), "\n") {
			line = strings.TrimSuffix(line, "\r")
			locs := re.FindAllStringIndex(line, -1)
			if len(locs) == 0 {
				continue
			}
			fm.Count += len(locs)
			if len(fm.Matches) < grepMaxPerFile {
				st := utf8.RuneCountInString(line[:locs[0][0]])
				en := utf8.RuneCountInString(line[:locs[0][1]])
				text, st, en := trimLine(line, st, en)
				fm.Matches = append(fm.Matches, Match{Line: i + 1, Text: text, Start: st, End: en})
			}
		}
		if fm.Count == 0 {
			return true
		}
		res.Total += fm.Count
		res.Files = append(res.Files, fm)
		if res.Total >= grepMaxMatches {
			res.Truncated = true
			return false
		}
		return true
	})
	return res, nil
}

// Replace previews (Apply false) or performs (Apply true) a replacement in every matching file, or only in
// q.Selected. Each file is kept as a version first, written atomically with its permissions and the account as owner.
// A file that changed while the replacement ran is skipped and reported, never overwritten blindly.
func (s *Site) Replace(ctx context.Context, q Query, now time.Time) (*GrepResult, error) {
	re, err := q.compile()
	if err != nil {
		return nil, err
	}
	if len(q.Replace) > 10000 {
		return nil, actions.InvalidParams("replacement: too long")
	}
	// A non-regex replacement is literal ($1 means $1).
	repl := func(b []byte) []byte {
		if q.Regex {
			return re.ReplaceAll(b, []byte(q.Replace))
		}
		return re.ReplaceAllLiteral(b, []byte(q.Replace))
	}
	var sel map[string]bool
	if len(q.Selected) > 0 {
		sel = map[string]bool{}
		for _, p := range q.Selected {
			c, err := clean(p)
			if err != nil {
				return nil, err
			}
			sel[c] = true
		}
	}
	res := &GrepResult{Files: []FileMatches{}}
	var changed []string
	res.Visited, res.Truncated = s.walk(ctx, q, func(rel string, _ int64) bool {
		if sel != nil && !sel[rel] {
			return true
		}
		b, ok := s.readText(rel)
		if !ok {
			return true
		}
		n := len(re.FindAllIndex(b, -1))
		if n == 0 {
			return true
		}
		fm := FileMatches{Path: rel, Count: n, Matches: []Match{}}
		for i, line := range strings.Split(string(b), "\n") {
			if loc := re.FindStringIndex(line); loc != nil && len(fm.Matches) < 5 {
				st := utf8.RuneCountInString(line[:loc[0]])
				text, st, en := trimLine(strings.TrimSuffix(line, "\r"), st, st+utf8.RuneCountInString(line[loc[0]:loc[1]]))
				fm.Matches = append(fm.Matches, Match{Line: i + 1, Text: text, Start: st, End: en})
			}
		}
		res.Total += n
		res.Files = append(res.Files, fm)
		changed = append(changed, rel)
		return len(changed) < replaceMaxApply
	})
	if len(changed) >= replaceMaxApply {
		res.Truncated = true
	}
	if !q.Apply {
		return res, nil
	}
	for i := range res.Files {
		fm := &res.Files[i]
		before, err := s.root.Lstat(fm.Path)
		b, ok := s.readText(fm.Path)
		if err != nil || !ok {
			fm.Error = "The file could not be read."
			continue
		}
		out := repl(b)
		if bytes.Equal(out, b) {
			continue
		}
		after, err := s.root.Lstat(fm.Path)
		if err != nil || !after.ModTime().Equal(before.ModTime()) || after.Size() != before.Size() {
			fm.Error = "The file changed while it was being replaced; it was left as it is."
			continue
		}
		s.snapshot(fm.Path, q.Retention, now)
		if err := s.atomicWrite(fm.Path, bytes.NewReader(out), after.Mode().Perm()); err != nil {
			fm.Error = "The file could not be written."
			continue
		}
		fm.Replaced = true
	}
	return res, nil
}
