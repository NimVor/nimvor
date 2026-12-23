#!/usr/bin/env bash
#
# Runs the local CA real-host test (agent/internal/localca, TestRealHostLocalCA)
# inside the real userland of each supported distribution, on x86_64 and, with
# user-mode emulation, aarch64:
#
#   tests/localca/containers.sh                       every image, both architectures
#   tests/localca/containers.sh "debian:12" amd64     one image, one architecture
#
# What this is: the distribution's own trust tools (update-ca-certificates,
# update-ca-trust), its own system bundle, its own openssl and curl, a real
# file system and a real TLS server. What it is not: a virtual machine. The
# kernel is the host's, there is no systemd and no SELinux enforcement, and
# aarch64 runs under qemu-user emulation, not on ARM hardware. The VM matrix in
# CI (realhost-vm) runs the same test in full VMs.
#
# Needs a running Docker daemon. For aarch64: qemu-user registered in
# binfmt_misc (docker run --privileged --rm tonistiigi/binfmt --install arm64).
# A minimal image that lacks the distribution's trust tool is first run as it
# is (the "tool missing" path), then the package is installed if the network
# allows it.

set -uo pipefail
cd "$(dirname "$0")/../.."
OUT=${OUT:-$(mktemp -d)}
ONLY_IMAGE=${1:-}
ONLY_ARCH=${2:-}
IMAGES=(ubuntu:22.04 ubuntu:24.04 debian:12 debian:13 almalinux:9 almalinux:10 rockylinux/rockylinux:9 rockylinux/rockylinux:10 redhat/ubi9 redhat/ubi10)
# Behind a proxy that re-signs HTTPS (as in some CI and sandbox networks) the
# containers need the proxy and its CA bundle to install packages.
PROXY_ENV=()
if [[ -n ${HTTPS_PROXY:-} ]]; then
    PROXY_ENV=(-e "HTTPS_PROXY=$HTTPS_PROXY" -e "https_proxy=$HTTPS_PROXY" -e "HTTP_PROXY=${HTTP_PROXY:-$HTTPS_PROXY}" -e "http_proxy=${HTTP_PROXY:-$HTTPS_PROXY}" -e "NO_PROXY=127.0.0.1,localhost" -e "no_proxy=127.0.0.1,localhost")
    # A proxy on the host's loopback is only reachable from the host's network.
    [[ $HTTPS_PROXY == *://127.0.0.1:* || $HTTPS_PROXY == *://localhost:* ]] && PROXY_ENV+=(--network host)
    [[ -f ${CA_BUNDLE:-/root/.ccr/ca-bundle.crt} ]] && PROXY_ENV+=(-v "${CA_BUNDLE:-/root/.ccr/ca-bundle.crt}:/ca-bundle.crt:ro")
fi

for arch in amd64 arm64; do
    [[ -z $ONLY_ARCH || $ONLY_ARCH == "$arch" ]] || continue
    (cd agent && CGO_ENABLED=0 GOOS=linux GOARCH=$arch go test -c -tags realhost -o "$OUT/localca.$arch.test" ./internal/localca) || exit 2
    (cd agent && CGO_ENABLED=0 GOOS=linux GOARCH=$arch go test -c -tags realhost -o "$OUT/netmode.$arch.test" ./internal/netmode) || exit 2
    (cd agent && CGO_ENABLED=0 GOOS=linux GOARCH=$arch go test -c -tags realhost -o "$OUT/localdns.$arch.test" ./internal/localdns) || exit 2
    (cd agent && CGO_ENABLED=0 GOOS=linux GOARCH=$arch go test -c -tags realhost -o "$OUT/mailcatch.$arch.test" ./internal/mailcatch) || exit 2
    (cd agent && CGO_ENABLED=0 GOOS=linux GOARCH=$arch go test -c -tags realhost -o "$OUT/pyenv.$arch.test" ./internal/pyenv) || exit 2
    (cd agent && CGO_ENABLED=0 GOOS=linux GOARCH=$arch go test -c -tags realhost -o "$OUT/deploy.$arch.test" ./internal/deploy) || exit 2
    (cd agent && CGO_ENABLED=0 GOOS=linux GOARCH=$arch go test -c -tags realhost -o "$OUT/recovery.$arch.test" ./internal/recovery) || exit 2
done

fail=0
for img in "${IMAGES[@]}"; do
    [[ -z $ONLY_IMAGE || $ONLY_IMAGE == "$img" ]] || continue
    for arch in amd64 arm64; do
        [[ -z $ONLY_ARCH || $ONLY_ARCH == "$arch" ]] || continue
        log="$OUT/$(echo "$img" | tr '/:' '__').$arch.log"
        # shellcheck disable=SC2016
        docker run --rm --platform "linux/$arch" "${PROXY_ENV[@]}" -v "$OUT/localca.$arch.test:/t/localca.test:ro" -v "$OUT/netmode.$arch.test:/t/netmode.test:ro" -v "$OUT/localdns.$arch.test:/t/localdns.test:ro" -v "$OUT/mailcatch.$arch.test:/t/mailcatch.test:ro" -v "$OUT/pyenv.$arch.test:/t/pyenv.test:ro" -v "$OUT/deploy.$arch.test:/t/deploy.test:ro" -v "$OUT/recovery.$arch.test:/t/recovery.test:ro" "$img" sh -c '
            run() { /t/localca.test -test.run RealHostLocalCA -test.count=1 -test.v 2>&1 | grep -v "TLS handshake error"; }
            A="-o Acquire::https::CaInfo=/ca-bundle.crt -o Acquire::Retries=3"
            echo "### $(. /etc/os-release; echo "$PRETTY_NAME") $(uname -m)"
            if ! command -v update-ca-certificates >/dev/null && ! command -v update-ca-trust >/dev/null; then
                echo "### without the distribution trust tool"; run
                if command -v apt-get >/dev/null; then
                    for f in /etc/apt/sources.list /etc/apt/sources.list.d/*; do [ -f "$f" ] && sed -i "s#http://#https://#" "$f"; done
                    (apt-get $A update -qq && apt-get $A install -y -qq ca-certificates openssl curl) >/tmp/apt.log 2>&1 || { echo "### package install not possible here"; tail -3 /tmp/apt.log; }
                fi
            fi
            if command -v update-ca-certificates >/dev/null || command -v update-ca-trust >/dev/null; then
                echo "### with the trust tool"; run
            fi
            # The network modes of the panel need a real Nginx (and ip, ss): installed from the distribution if the network allows.
            echo "### network modes"
            if command -v apt-get >/dev/null; then
                apt-get $A install -y -qq nginx iproute2 procps >/tmp/apt2.log 2>&1 || echo "### nginx not installable here"
            elif command -v dnf >/dev/null; then
                dnf install -y -q nginx iproute procps-ng >/tmp/dnf.log 2>&1 || echo "### nginx not installable here"
            fi
            # Local domains: the real hosts file and resolver; a wildcard through a real dnsmasq when it can be installed.
            echo "### local domains"
            if command -v apt-get >/dev/null; then apt-get $A install -y -qq dnsmasq-base >/dev/null 2>&1; elif command -v dnf >/dev/null; then dnf install -y -q dnsmasq >/dev/null 2>&1; fi
            /t/localdns.test -test.run RealHostLocalDomains -test.count=1 -test.v 2>&1
            # Mail inbox: the real SMTP server; the PHP part runs only where php is installed (skipped otherwise).
            echo "### mail inbox"
            /t/mailcatch.test -test.run RealHost -test.count=1 -test.v 2>&1
            # Developer tools: a real account, real git and a real venv (best effort: git, python3 and the venv module).
            echo "### developer tools"
            if command -v apt-get >/dev/null; then apt-get $A install -y -qq git python3 python3-venv util-linux >/dev/null 2>&1; elif command -v dnf >/dev/null; then dnf install -y -q git python3 util-linux >/dev/null 2>&1; fi
            /t/pyenv.test -test.run RealHostPython -test.count=1 -test.v 2>&1
            /t/deploy.test -test.run RealHostGit -test.count=1 -test.v 2>&1
            echo "### sleep recovery (a real clock step; skipped where the clock cannot be set)"
            /t/recovery.test -test.run RealClock -test.count=1 -test.v 2>&1
            if command -v nginx >/dev/null && command -v ip >/dev/null; then
                /t/netmode.test -test.run RealHostNetworkModes -test.count=1 -test.v 2>&1 | grep -v "TLS handshake error"
            fi
            ' > "$log" 2>&1
        if grep -q -- '--- FAIL\|^FAIL\|panic' "$log"; then st=FAIL; fail=1; elif grep -q -- '--- SKIP' "$log"; then st=SKIP; elif grep -q -- '--- PASS' "$log"; then st=PASS; else st=NORUN; fi
        printf '%-28s %-6s %s  (%s)\n' "$img" "$arch" "$st" "$log"
    done
done
exit $fail
