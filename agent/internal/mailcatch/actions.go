package mailcatch

import (
	"context"
	"encoding/base64"
	"encoding/json"
	"fmt"
	"net"
	"time"

	"github.com/NimVor/nimvor/agent/internal/actions"
	"github.com/NimVor/nimvor/agent/internal/host"
)

type listReq struct {
	Query  string `json:"query,omitempty"`
	Limit  int    `json:"limit,omitempty"`
	Offset int    `json:"offset,omitempty"`
}

type idReq struct {
	ID    string `json:"id"`
	Index int    `json:"index,omitempty"`
}

type configReq struct {
	Enabled     bool `json:"enabled"`
	Port        int  `json:"port,omitempty"`
	MaxMessages int  `json:"max_messages,omitempty"`
	MaxMB       int  `json:"max_mb,omitempty"`
}

// Status describes the inbox: whether it is on and listening, where applications connect, how much it holds.
func Status(env *host.Env) map[string]any {
	c := Load(env)
	s := theSink(env)
	running, port := s.Running()
	n, size := s.store.Count()
	return map[string]any{
		"enabled": c.Enabled, "running": running, "port": c.Port, "listening_port": port,
		"host": "127.0.0.1", "messages": n, "bytes": size,
		"max_messages": c.MaxMessages, "max_mb": c.MaxMB,
		"smtp": map[string]any{"host": "127.0.0.1", "port": c.Port, "encryption": "none", "authentication": "none (any user name and password are accepted and not kept)"},
	}
}

// Register adds the inbox actions.
func Register(r *actions.Registry, env *host.Env) {
	s := theSink(env)

	r.Register(actions.Action{Name: "mailcatch.status", Description: "The local development mail inbox: whether it is on and listening (127.0.0.1 only), the port applications use, how many messages it holds and its limits. Changes nothing.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		return Status(env), nil
	}})

	r.Register(actions.Action{Name: "mailcatch.configure", Mutating: true, Timeout: 30 * time.Second, Description: "Turn the local development mail inbox on or off and choose its port (1024-65535, loopback only) and limits. The inbox keeps every message and delivers none; a port that is taken is refused and the previous setting kept.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in configReq
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if in.Port != 0 && (in.Port < 1024 || in.Port > 65535) {
			return nil, actions.InvalidParams("port: use a port from 1024 to 65535")
		}
		old := Load(env)
		c := old
		c.Enabled = in.Enabled
		if in.Port != 0 {
			c.Port = in.Port
		}
		if in.MaxMessages != 0 {
			c.MaxMessages = in.MaxMessages
		}
		if in.MaxMB != 0 {
			c.MaxMB = in.MaxMB
		}
		c = c.normalized()
		if err := s.Apply(c); err != nil {
			s.Apply(old)
			return nil, actions.Conflict(fmt.Sprintf("The inbox could not listen on 127.0.0.1:%d (%v). Choose another port; the previous setting was kept.", c.Port, shortErr(err)))
		}
		if err := save(env, c); err != nil {
			s.Apply(old)
			return nil, err
		}
		if c.Enabled {
			// Prove it: a real connection to the port must answer as the inbox.
			conn, err := net.DialTimeout("tcp", fmt.Sprintf("127.0.0.1:%d", c.Port), 3*time.Second)
			if err != nil {
				s.Apply(old)
				save(env, old)
				return nil, actions.Failed("The inbox was started but does not answer, so the previous setting was restored.", err.Error())
			}
			conn.Close()
		}
		s.store.mu.Lock()
		s.store.prune(c)
		s.store.mu.Unlock()
		return Status(env), nil
	}})

	r.Register(actions.Action{Name: "mailcatch.list", Description: "The messages in the local development inbox, newest first, optionally filtered by a search text (sender, recipients, subject, text). Changes nothing.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in listReq
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		if in.Limit <= 0 || in.Limit > 200 {
			in.Limit = 50
		}
		if in.Offset < 0 {
			in.Offset = 0
		}
		items, total, size := s.store.List(in.Query, in.Limit, in.Offset)
		return map[string]any{"messages": items, "total": total, "bytes": size}, nil
	}})

	r.Register(actions.Action{Name: "mailcatch.get", Description: "One caught message: envelope, every header, the plain-text and HTML bodies and the list of attachments. Changes nothing.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in idReq
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		return s.store.Get(in.ID)
	}})

	r.Register(actions.Action{Name: "mailcatch.attachment", Description: "One attachment of a caught message (base64, at most 10 MB), under a harmless file name. Changes nothing.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in idReq
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		a, data, err := s.store.Attachment(in.ID, in.Index)
		if err != nil {
			return nil, err
		}
		return map[string]any{"name": a.Name, "type": a.Type, "size": a.Size, "data": base64.StdEncoding.EncodeToString(data)}, nil
	}})

	r.Register(actions.Action{Name: "mailcatch.raw", Description: "A caught message exactly as received (base64, at most 25 MB). Changes nothing.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in idReq
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		b, err := s.store.Raw(in.ID)
		if err != nil {
			return nil, err
		}
		return map[string]any{"name": in.ID + ".eml", "size": len(b), "data": base64.StdEncoding.EncodeToString(b)}, nil
	}})

	r.Register(actions.Action{Name: "mailcatch.delete", Mutating: true, Description: "Delete one caught message from the local development inbox.", Handler: func(ctx context.Context, raw json.RawMessage) (any, error) {
		var in idReq
		if err := host.Decode(raw, &in); err != nil {
			return nil, err
		}
		return map[string]any{"deleted": in.ID}, s.store.Delete(in.ID)
	}})

	r.Register(actions.Action{Name: "mailcatch.clear", Mutating: true, Description: "Delete every message in the local development inbox.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		return map[string]any{"deleted": s.store.Clear()}, nil
	}})
}

func shortErr(err error) string {
	if ne, ok := err.(*net.OpError); ok && ne.Err != nil {
		return ne.Err.Error()
	}
	return err.Error()
}
