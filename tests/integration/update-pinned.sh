#!/usr/bin/env bash
# installer/update.sh on a checkout pinned to a release (detached HEAD, as the install command leaves it): it must hand over to
# "nimvor update" instead of stopping, and say what to do when that command is missing. Needs root and git.
set -Eeuo pipefail
[[ $EUID -eq 0 ]] || { echo "SKIP: needs root"; exit 0; }
[[ -d /opt/nimvor && -d /etc/nimvor ]] || { echo "SKIP: update.sh needs an installed NimVor (/opt/nimvor, /etc/nimvor)"; exit 0; }
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
tmp=$(mktemp -d)
mkdir -p "$tmp/src/installer" "$tmp/bin"
cp "$root/installer/update.sh" "$tmp/src/installer/"
git -C "$tmp/src" init -q .
git -C "$tmp/src" -c user.email=t@t -c user.name=t add -A
git -C "$tmp/src" -c user.email=t@t -c user.name=t commit -qm x
git -C "$tmp/src" checkout -q --detach HEAD
printf '#!/bin/sh\necho FAKE-NIMVOR "$@"\n' >"$tmp/bin/nimvor"
chmod +x "$tmp/bin/nimvor"
out=$(PATH="$tmp/bin:$PATH" bash "$tmp/src/installer/update.sh" 2>&1 || true)
grep -q 'FAKE-NIMVOR update' <<<"$out" || { echo "FAIL: a pinned checkout was not handed to nimvor update:"; echo "$out"; exit 1; }
out=$(PATH=/usr/bin:/bin bash "$tmp/src/installer/update.sh" 2>&1 || true)
grep -q 'nimvor command was not found' <<<"$out" || { echo "FAIL: no message when the nimvor command is missing:"; echo "$out"; exit 1; }
echo "PASS: a release-pinned checkout is updated through nimvor update"
