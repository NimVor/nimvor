package streammgr

import (
	"context"
	"encoding/json"
	"encoding/xml"
	"fmt"
	"io"
	"net/http"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
)

// Stats is what a running streaming server says about itself. Fields the server does not report stay at their
// zero value and Known says which were read, so the panel shows "Unavailable" rather than a made-up number.
type Stats struct {
	ID string `json:"id"`
	// User is the account the stream belongs to, and Active whether its service is running: the panel keeps both with
	// each sample (plan quotas count by account, and a stream that stopped is told apart from one without a source).
	User      string `json:"user"`
	Active    bool   `json:"active"`
	Reachable bool   `json:"reachable"`
	// Online: a broadcaster is connected to the stream.
	Online      bool   `json:"online"`
	Listeners   int    `json:"listeners"`
	Peak        int    `json:"peak_listeners"`
	Bitrate     int    `json:"bitrate_kbps"`
	StreamStart string `json:"stream_start,omitempty"`
	ServerStart string `json:"server_start,omitempty"`
	// BytesSent is the total the stream has sent to listeners since its broadcaster connected (it restarts from zero
	// with each connection); the panel turns it into traffic per day.
	BytesSent int64    `json:"bytes_sent"`
	Known     []string `json:"known"`
	Error     string   `json:"error,omitempty"`
}

var statsClient = &http.Client{Timeout: 3 * time.Second}

type icecastStats struct {
	Listeners        int    `xml:"listeners"`
	StreamKBytesSent int64  `xml:"stream_kbytes_sent"`
	ServerStart      string `xml:"server_start_iso8601"`
	Sources          []struct {
		Mount     string `xml:"mount,attr"`
		Listeners int    `xml:"listeners"`
		Peak      int    `xml:"listener_peak"`
		Start     string `xml:"stream_start_iso8601"`
		Bitrate   string `xml:"bitrate"`
		AudioInfo string `xml:"audio_info"`
		BytesSent int64  `xml:"total_bytes_sent"`
	} `xml:"source"`
}

func get(ctx context.Context, url, user, pass string) ([]byte, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
	if err != nil {
		return nil, err
	}
	if user != "" {
		req.SetBasicAuth(user, pass)
	}
	resp, err := statsClient.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("the server answered %s", resp.Status)
	}
	return io.ReadAll(io.LimitReader(resp.Body, 2<<20))
}

// addKnown appends the names that are not in list yet.
func addKnown(list []string, names ...string) []string {
	for _, n := range names {
		have := false
		for _, l := range list {
			have = have || l == n
		}
		if !have {
			list = append(list, n)
		}
	}
	return list
}

func atoi(v string) int { n, _ := strconv.Atoi(strings.TrimSpace(v)); return n }

// bitrateOf reads the bitrate from Icecast's source element ("128" or "bitrate=128;channels=2").
func bitrateOf(bitrate, audioInfo string) int {
	if n := atoi(bitrate); n > 0 {
		return n
	}
	for _, kv := range strings.Split(audioInfo, ";") {
		if k, v, ok := strings.Cut(kv, "="); ok && (k == "bitrate" || k == "ice-bitrate") {
			return atoi(v)
		}
	}
	return 0
}

// collect asks the stream's server (on the loopback address, with the stream's own administration password).
func collect(ctx context.Context, s Stream) Stats {
	st := Stats{ID: s.ID, Known: []string{}}
	base := fmt.Sprintf("http://127.0.0.1:%d", s.Port)
	if s.Kind == Shoutcast {
		b, err := get(ctx, base+"/statistics?json=1", "", "")
		if err != nil {
			st.Error = "The server did not answer."
			return st
		}
		st.Reachable = true
		var doc struct {
			Streams []map[string]any `json:"streams"`
		}
		if json.Unmarshal(b, &doc) != nil || len(doc.Streams) == 0 {
			st.Error = "The server's statistics could not be read."
			return st
		}
		m := doc.Streams[0]
		num := func(k string) (int, bool) {
			switch v := m[k].(type) {
			case float64:
				return int(v), true
			case string:
				return atoi(v), v != ""
			}
			return 0, false
		}
		if n, ok := num("currentlisteners"); ok {
			st.Listeners = n
			st.Known = append(st.Known, "listeners")
		}
		if n, ok := num("peaklisteners"); ok {
			st.Peak = n
			st.Known = append(st.Known, "peak")
		}
		if n, ok := num("bitrate"); ok {
			st.Bitrate = n
			st.Known = append(st.Known, "bitrate")
		}
		if n, ok := num("streamstatus"); ok {
			st.Online = n == 1
			st.Known = append(st.Known, "online")
		}
		return st
	}
	b, err := get(ctx, base+"/admin/stats.xml", "admin", s.AdminPassword)
	if err != nil {
		st.Error = "The server did not answer."
		return st
	}
	var is icecastStats
	if xml.Unmarshal(b, &is) != nil {
		st.Reachable = true
		st.Error = "The server's statistics could not be read."
		return st
	}
	st.Reachable = true
	st.ServerStart = is.ServerStart
	st.Known = append(st.Known, "online")
	extra := map[string]bool{}
	for _, m := range s.ExtraMounts {
		extra[m] = true
	}
	for _, src := range is.Sources {
		switch {
		case src.Mount == s.Mount:
			st.Online = true
			st.Listeners, st.Peak, st.StreamStart = st.Listeners+src.Listeners, st.Peak+src.Peak, src.Start
			st.BytesSent += src.BytesSent
			st.Known = addKnown(st.Known, "listeners", "peak_listeners", "bytes_sent")
			if br := bitrateOf(src.Bitrate, src.AudioInfo); br > 0 {
				st.Bitrate = br
				st.Known = addKnown(st.Known, "bitrate")
			}
		case extra[src.Mount]:
			// Another mountpoint of the same server: its listeners and traffic are the stream's too.
			st.Listeners, st.Peak, st.BytesSent = st.Listeners+src.Listeners, st.Peak+src.Peak, st.BytesSent+src.BytesSent
			st.Known = addKnown(st.Known, "listeners", "peak_listeners", "bytes_sent")
		}
	}
	return st
}

func registerStats(r *actions.Registry, env *host.Env) {
	r.Register(actions.Action{Name: "streams.stats", Description: "What each running streaming server reports: whether a broadcaster is connected, current and peak listeners, bitrate, uptime and the total sent since it started. Asked on the loopback address; a figure the server does not report is left out of 'known'.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		st := load(env)
		out := make([]Stats, len(st.Streams))
		var wg sync.WaitGroup
		sem := make(chan struct{}, 8)
		for i, s := range st.Streams {
			active := env.UnitActive(ctx, s.Unit()) || env.Cfg.SimulateCommands
			if !active {
				out[i] = Stats{ID: s.ID, User: s.User, Known: []string{}, Error: "The stream is stopped."}
				continue
			}
			wg.Add(1)
			go func(i int, s Stream) {
				defer wg.Done()
				sem <- struct{}{}
				defer func() { <-sem }()
				out[i] = collect(ctx, s)
				out[i].User, out[i].Active = s.User, true
			}(i, s)
		}
		wg.Wait()
		return map[string]any{"stats": out}, nil
	}})
}
