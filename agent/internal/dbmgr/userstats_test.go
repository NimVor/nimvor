package dbmgr

import "testing"

func TestParseUserStats(t *testing.T) {
	got := parseUserStats([][]string{
		{"shop", "12", "3.5", "1.25", "1000", "500", "70", "20", "10"},
		{"", "1", "0", "0", "0", "0", "0", "0", "0"}, // no user name: ignored
		{"short", "1"}, // malformed: ignored
	})
	if len(got) != 1 || got[0].User != "shop" || got[0].Statements != 100 || got[0].BusyTime != 3.5 || got[0].CPUTime != 1.25 || got[0].RowsRead != 1000 || got[0].Connections != 12 {
		t.Fatalf("%+v", got)
	}
	s, ok := settingByKey("userstat")
	if !ok || s.Kind != kindBool || !s.Dynamic {
		t.Fatalf("userstat setting: %+v", s)
	}
	if f, q, err := s.normalize("on"); err != nil || f != "ON" || q != "ON" {
		t.Fatalf("%q %q %v", f, q, err)
	}
}
