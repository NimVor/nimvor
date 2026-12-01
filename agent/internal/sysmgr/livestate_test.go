package sysmgr

import "testing"

func TestClassifyNeverClaimsWhatWasNotConfirmed(t *testing.T) {
	for _, c := range []struct {
		name string
		o    Observation
		want LiveState
	}{
		{"not installed", Observation{}, StateNotInstalled},
		{"not installed beats everything", Observation{Installed: false, PatchApplied: True(), Connected: True()}, StateNotInstalled},
		{"installed and nothing known", Observation{Installed: true}, ""},
		{"an error wins over good facts", Observation{Installed: true, Error: "boom", PatchApplied: True()}, StateProviderError},
		{"switched off", Observation{Installed: true, Enabled: False(), Registered: True()}, StateInstalledDisabled},
		{"unsupported kernel", Observation{Installed: true, Enabled: True(), KernelSupported: False(), Registered: True(), Connected: True()}, StateUnsupportedKernel},
		{"on but not registered", Observation{Installed: true, Enabled: True(), Registered: False()}, StateEnabledUnregistered},
		{"registered but cannot connect", Observation{Installed: true, Registered: True(), Connected: False()}, StateRegisteredDisconnected},
		{"cannot connect, registration unknown: not claimed", Observation{Installed: true, Connected: False()}, ""},
		{"connected and working", Observation{Installed: true, Registered: True(), Connected: True()}, StateConnected},
		{"connected but registration refused", Observation{Installed: true, Registered: False(), Connected: True()}, StateEnabledUnregistered},
		{"a patch is waiting", Observation{Installed: true, Registered: True(), Connected: True(), PatchAvailable: True()}, StatePatchAvailable},
		{"a patch is applied", Observation{Installed: true, Registered: True(), Connected: True(), PatchApplied: True()}, StatePatchApplied},
		{"applied beats available", Observation{Installed: true, PatchApplied: True(), PatchAvailable: True()}, StatePatchApplied},
		{"applied reported false is not applied", Observation{Installed: true, PatchApplied: False()}, ""},
		{"disconnected beats a stale applied", Observation{Installed: true, Registered: True(), Connected: False(), PatchApplied: True()}, StateRegisteredDisconnected},
	} {
		if got := Classify(c.o); got != c.want {
			t.Errorf("%s: %q, want %q", c.name, got, c.want)
		}
	}
}

func TestEveryStateHasWordsAndOnlyAppliedProtects(t *testing.T) {
	if len(LiveStates) != 9 {
		t.Fatalf("nine states: %d", len(LiveStates))
	}
	seen := map[string]bool{}
	for _, s := range LiveStates {
		if s.Label() == "" || s.Explain() == "" || seen[s.Label()] {
			t.Errorf("%s: label %q explain %q", s, s.Label(), s.Explain())
		}
		seen[s.Label()] = true
		if s.Protecting() != (s == StatePatchApplied) {
			t.Errorf("%s protecting=%v", s, s.Protecting())
		}
	}
	if LiveState("").Protecting() || LiveState("").Label() == "" {
		t.Error("an unconfirmed status protects nothing and still has words")
	}
}
