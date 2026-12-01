package sysmgr

// The state of a live patching provider, in nine distinct states. Which state applies is decided only from facts the
// provider itself reported (an Observation): a fact that was not read is nil and never counts as true, so the model can
// never say patches are applied, or that a provider is connected, unless something confirmed it. When the facts are not
// enough, the state is empty and the page says the status is not confirmed.
//
// Provider-specific code (reading a client's own output) fills an Observation; this file knows nothing about any vendor.
type LiveState string

const (
	StateNotInstalled           LiveState = "not_installed"
	StateInstalledDisabled      LiveState = "installed_disabled"
	StateEnabledUnregistered    LiveState = "enabled_unregistered"
	StateRegisteredDisconnected LiveState = "registered_disconnected"
	StateConnected              LiveState = "connected_operational"
	StatePatchAvailable         LiveState = "patch_available"
	StatePatchApplied           LiveState = "patch_applied"
	StateUnsupportedKernel      LiveState = "unsupported_kernel"
	StateProviderError          LiveState = "provider_error"
)

// LiveStates lists the states in the order the page explains them.
var LiveStates = []LiveState{StateNotInstalled, StateInstalledDisabled, StateEnabledUnregistered, StateRegisteredDisconnected, StateConnected, StatePatchAvailable, StatePatchApplied, StateUnsupportedKernel, StateProviderError}

// Observation holds what is known about a provider. A nil pointer means "not read".
type Observation struct {
	Installed       bool
	Enabled         *bool // the client or its service is switched on
	Registered      *bool // it has a token or licence key the provider accepted
	Connected       *bool // it can reach the provider's servers now
	KernelSupported *bool // the provider has patches for this kernel version at all
	PatchAvailable  *bool // a patch for the running kernel is waiting to be applied
	PatchApplied    *bool // patches for the running kernel are applied
	Error           string
}

// True and False build the pointers an Observation takes.
func True() *bool  { t := true; return &t }
func False() *bool { f := false; return &f }

func is(b *bool, v bool) bool { return b != nil && *b == v }

// Classify names the state the facts prove. The order matters: what stops everything else comes first, and the
// positive states need their own explicit fact.
func Classify(o Observation) LiveState {
	switch {
	case !o.Installed:
		return StateNotInstalled
	case o.Error != "":
		return StateProviderError
	case is(o.Enabled, false):
		return StateInstalledDisabled
	case is(o.KernelSupported, false):
		return StateUnsupportedKernel
	case is(o.Registered, false):
		return StateEnabledUnregistered
	case is(o.Registered, true) && is(o.Connected, false):
		return StateRegisteredDisconnected
	case is(o.PatchApplied, true):
		return StatePatchApplied
	case is(o.PatchAvailable, true):
		return StatePatchAvailable
	case is(o.Connected, true) && !is(o.Registered, false):
		return StateConnected
	}
	return "" // installed, but nothing was confirmed
}

// Label is what a person reads.
func (s LiveState) Label() string {
	switch s {
	case StateNotInstalled:
		return "Not installed"
	case StateInstalledDisabled:
		return "Installed but disabled"
	case StateEnabledUnregistered:
		return "Enabled but not registered"
	case StateRegisteredDisconnected:
		return "Registered but disconnected"
	case StateConnected:
		return "Connected and operational"
	case StatePatchAvailable:
		return "Patch available"
	case StatePatchApplied:
		return "Patch applied"
	case StateUnsupportedKernel:
		return "Unsupported kernel"
	case StateProviderError:
		return "Provider error"
	}
	return "Installed; status not confirmed by the provider"
}

// Explain says what the state means and what to do about it.
func (s LiveState) Explain() string {
	switch s {
	case StateNotInstalled:
		return "The provider's client is not on this server."
	case StateInstalledDisabled:
		return "The client is installed but switched off, so no patches are being applied."
	case StateEnabledUnregistered:
		return "The client is on, but it has no accepted token or licence key yet."
	case StateRegisteredDisconnected:
		return "The client is registered but cannot reach the provider now, so new patches are not arriving."
	case StateConnected:
		return "The client is working and connected. No applied patch has been confirmed for the running kernel."
	case StatePatchAvailable:
		return "A patch for the running kernel is waiting to be applied."
	case StatePatchApplied:
		return "Patches for the running kernel are applied, as the provider itself reports."
	case StateUnsupportedKernel:
		return "The provider has no patches for this kernel version, so it is not protecting it."
	case StateProviderError:
		return "The provider's client reported an error."
	}
	return "NimVor could not read a confirmed status from this provider, so it does not claim that patching is active."
}

// Protecting reports whether the state confirms that the running kernel is being patched. Only one does.
func (s LiveState) Protecting() bool { return s == StatePatchApplied }
