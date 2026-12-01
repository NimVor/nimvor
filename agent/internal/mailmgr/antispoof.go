package mailmgr

import (
	"sort"
	"strings"
)

// Own-domain anti-spoofing. Mail that claims to come from one of the domains hosted here, but arrives from
// outside, is only genuine when it is DKIM-signed by that domain (or a sibling subdomain). Outgoing mail of
// the accounts themselves is submitted authenticated or from this server, so it is never questioned.
// Everything else that uses a hosted domain as its sender gets a heavy score from Rspamd, which files it into
// Junk or refuses it at the usual thresholds.
//
// Two files in Rspamd's local.d carry it, both marked as NimVor's: rspamd.lua (the rule, loaded by Rspamd
// itself) and nimvor-own-domains.map (the domains; Rspamd re-reads it on its own, so adding a domain does not
// need a restart).

const (
	ownDomainsMap   = "nimvor-own-domains.map"
	ownDomainsLua   = "rspamd.lua"
	antiSpoofSymbol = "NIMVOR_OWN_DOMAIN_SPOOF"
	antiSpoofScore  = "8.0"
)

// luaMarker is the marker as a Lua comment ("#" starts no comment in Lua, and Rspamd's loader rejects it). It still
// contains spamMarker, so the file is recognised as NimVor's.
const luaMarker = "-- " + spamMarker

// ownDomains is the content of the domains map: the hosted domains that are delivered on this server.
func ownDomains(d Data) string {
	var names []string
	for name := range d.Domains {
		if d.route(name) == RouteLocal {
			names = append(names, strings.ToLower(name))
		}
	}
	sort.Strings(names)
	out := spamMarker + "\n"
	if len(names) > 0 {
		out += strings.Join(names, "\n") + "\n"
	}
	return out
}

// antiSpoofLua is the rule. A message is flagged only when its From domain is hosted here and it was neither
// sent by an authenticated user, nor from this machine, nor DKIM-signed by an aligned domain.
func antiSpoofLua() string {
	return luaMarker + `
local own = rspamd_config:add_map({
  type = 'set',
  url = '/etc/rspamd/local.d/` + ownDomainsMap + `',
  description = 'Domains hosted by NimVor',
})

local function aligned(a, b)
  if a == b then return true end
  return a:sub(-(#b + 1)) == '.' .. b or b:sub(-(#a + 1)) == '.' .. a
end

rspamd_config:register_symbol({
  name = '` + antiSpoofSymbol + `',
  type = 'postfilter',
  score = ` + antiSpoofScore + `,
  group = 'nimvor',
  description = 'Sender is a domain hosted here but the message did not come from it',
  callback = function(task)
    local from = task:get_from('mime')
    if not from or #from == 0 then return false end
    local fdom
    for _, a in ipairs(from) do
      local d = a.domain and a.domain:lower()
      if d and own:get_key(d) then fdom = d break end
    end
    if not fdom then return false end
    if task:get_user() then return false end
    local ip = task:get_from_ip()
    if ip and ip:is_local() then return false end
    local tr = task:get_symbol('DKIM_TRACE')
    if tr and tr[1] and tr[1].options then
      for _, o in ipairs(tr[1].options) do
        if o:sub(-1) == '+' then
          local sd = o:sub(1, -3):lower()
          if aligned(sd, fdom) then return false end
        end
      end
    end
    task:insert_result('` + antiSpoofSymbol + `', 1.0, fdom)
    return false
  end,
})
`
}
