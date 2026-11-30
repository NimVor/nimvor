package dbmgr

import (
	"context"
	"encoding/json"
	"strconv"
	"strings"

	"github.com/NimVor/nimvor/agent/internal/actions"
)

// UserStat is what MariaDB's per-user statistics say one database user did since the statistics were switched
// on (or the server started): cumulative counters.
type UserStat struct {
	User        string  `json:"user"`
	Connections int64   `json:"connections"`
	BusyTime    float64 `json:"busy_seconds"` // time the user's statements ran
	CPUTime     float64 `json:"cpu_seconds"`
	RowsRead    int64   `json:"rows_read"`
	Statements  int64   `json:"statements"` // select + update + other
}

func parseUserStats(rows [][]string) []UserStat {
	out := []UserStat{}
	for _, r := range rows {
		if len(r) < 9 || r[0] == "" {
			continue
		}
		i := func(s string) int64 { n, _ := strconv.ParseInt(strings.TrimSpace(s), 10, 64); return n }
		f := func(s string) float64 { n, _ := strconv.ParseFloat(strings.TrimSpace(s), 64); return n }
		out = append(out, UserStat{User: r[0], Connections: i(r[1]), BusyTime: f(r[2]), CPUTime: f(r[3]), RowsRead: i(r[4]), Statements: i(r[6]) + i(r[7]) + i(r[8])})
	}
	return out
}

func registerUserStats(r *actions.Registry, c Client) {
	r.Register(actions.Action{Name: "db.user_stats", Description: "Database server: what each database user did (statements, time the statements ran, CPU time, rows read) from MariaDB's per-user statistics, as cumulative counters. available is false on a server without them (MySQL) and enabled false while the userstat setting is off. Read-only.", Handler: func(ctx context.Context, _ json.RawMessage) (any, error) {
		out := map[string]any{"available": false, "enabled": false, "users": []UserStat{}}
		vars, err := c.variables(ctx, []string{"userstat"})
		if err != nil {
			return nil, actions.Failed("The database server is not reachable.", err.Error())
		}
		v, has := vars["userstat"]
		if !has {
			return out, nil
		}
		out["available"] = true
		if !strings.EqualFold(v, "ON") && v != "1" {
			return out, nil
		}
		out["enabled"] = true
		rows, err := c.Query(ctx, "SELECT USER, TOTAL_CONNECTIONS, BUSY_TIME, CPU_TIME, ROWS_READ, ROWS_SENT, SELECT_COMMANDS, UPDATE_COMMANDS, OTHER_COMMANDS FROM information_schema.USER_STATISTICS;")
		if err != nil {
			return nil, actions.Failed("The per-user statistics could not be read.", err.Error())
		}
		out["users"] = parseUserStats(rows)
		return out, nil
	}})
}
