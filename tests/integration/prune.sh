#!/usr/bin/env bash
# The installer keeps only the newest panel.old.<time> folder and touches nothing else in the install folder.
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
fail() { echo "FAIL: $*" >&2; exit 1; }
# shellcheck source=../../installer/lib/prune.sh
source "$ROOT/installer/lib/prune.sh"

mkdir -p "$T/panel" "$T/plugins" "$T/panel.old.1795353567" "$T/panel.old.1795414156" "$T/panel.old.1795717414" "$T/panel.old.9" "$T/panel.old.notatime" "$T/panel.older.1"
touch "$T/panel.old.1795353567/marker" "$T/panel.old.file"
ln -s "$T/plugins" "$T/panel.old.77"

out=$(nv_prune_old_panels "$T" 1)
[[ $(wc -l <<<"$out") -eq 3 ]] || fail "expected 3 removals, got: $out"
[[ -d $T/panel.old.1795717414 ]] || fail "the newest was removed"
for gone in panel.old.1795353567 panel.old.1795414156 panel.old.9; do [[ ! -e $T/$gone ]] || fail "$gone was kept"; done
# Not of the exact form, not a folder, or a link: untouched.
for kept in panel panel.old.notatime panel.older.1 panel.old.file panel.old.77 plugins; do [[ -e $T/$kept || -L $T/$kept ]] || fail "$kept was removed"; done
[[ -d $T/plugins ]] || fail "a link was followed"
# Running it again changes nothing; a missing folder is fine; keep 2 keeps two.
[[ -z $(nv_prune_old_panels "$T" 1) ]] || fail "second run removed something"
nv_prune_old_panels "$T/none" 1
mkdir "$T/panel.old.100" "$T/panel.old.200" "$T/panel.old.300"
nv_prune_old_panels "$T" 2 >/dev/null
[[ -d $T/panel.old.1795717414 && -d $T/panel.old.300 && ! -d $T/panel.old.200 ]] || fail "keep 2"
echo "prune: ok"
