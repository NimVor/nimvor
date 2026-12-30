# NimVor developer tasks.

GO      ?= go
PHP     ?= php
VERSION ?= $(shell cat VERSION 2>/dev/null || echo dev)

.PHONY: all build signer test test-agent test-signer test-panel lint smoke upgrade-test e2e dev clean release

all: lint test

build: dist/nimvor-agent

dist/nimvor-agent: $(shell find agent -name '*.go')
	cd agent && CGO_ENABLED=0 $(GO) build -trimpath -ldflags "-s -w -X main.version=$(VERSION)" -o ../dist/nimvor-agent ./cmd/nimvor-agent

# The plugin signer for the maintainer's own computer (no cgo). One binary per system, in dist/signer.
SIGNER_FLAGS = -trimpath -ldflags "-s -w -X main.version=$(VERSION)"

signer:
	cd tools/plugin-signer && CGO_ENABLED=0 GOOS=linux GOARCH=amd64 $(GO) build $(SIGNER_FLAGS) -o ../../dist/signer/nimvor-plugin-signer-linux-amd64 .
	cd tools/plugin-signer && CGO_ENABLED=0 GOOS=linux GOARCH=arm64 $(GO) build $(SIGNER_FLAGS) -o ../../dist/signer/nimvor-plugin-signer-linux-arm64 .
	cd tools/plugin-signer && CGO_ENABLED=0 GOOS=darwin GOARCH=amd64 $(GO) build $(SIGNER_FLAGS) -o ../../dist/signer/nimvor-plugin-signer-macos-intel .
	cd tools/plugin-signer && CGO_ENABLED=0 GOOS=darwin GOARCH=arm64 $(GO) build $(SIGNER_FLAGS) -o ../../dist/signer/nimvor-plugin-signer-macos-apple .
	cd tools/plugin-signer && CGO_ENABLED=0 GOOS=windows GOARCH=amd64 $(GO) build $(SIGNER_FLAGS) -o ../../dist/signer/nimvor-plugin-signer-windows.exe .

test: test-agent test-signer test-panel

test-signer:
	cd tools/plugin-signer && $(GO) vet ./... && $(GO) test -race ./...

test-agent:
	cd agent && $(GO) vet ./... && $(GO) test -race ./...

test-panel: panel/vendor/autoload.php
	cd panel && vendor/bin/phpunit

lint: panel/vendor/autoload.php
	@test -z "$$(cd agent && gofmt -l .)" || (echo "gofmt needed:"; cd agent && gofmt -l .; exit 1)
	@test -z "$$(cd tools/plugin-signer && gofmt -l .)" || (echo "gofmt needed:"; cd tools/plugin-signer && gofmt -l .; exit 1)
	cd panel && find app bin config database public resources routes tests -name '*.php' -print0 | xargs -0 -n1 -P4 $(PHP) -l > /dev/null
	@! grep -nE 'install .*/dev/(stdin|fd/)' installer/*.sh scripts/*.sh || (echo 'install must not read its source from /dev/stdin: uutils coreutils (Ubuntu 26.04) fails when the destination exists'; exit 1)
	for f in installer/install.sh installer/upgrade.sh installer/uninstall.sh scripts/dev.sh tests/integration/smoke.sh tests/integration/cli-wrapper.sh tests/integration/telemetry.sh installer/telemetry.sh installer/config/nimvor-cli installer/lib/desktop.sh installer/lib/profiles.sh installer/lib/prune.sh installer/lib/debian.sh tests/integration/prune.sh tests/integration/update-pinned.sh tests/integration/desktop.sh tests/integration/profiles.sh tests/integration/profiles-live.sh tests/integration/profiles-install.sh tests/integration/upgrade.sh tests/integration/public-https.sh tests/integration/preview-validation.sh tests/integration/podman-reboot.sh tests/e2e/run.sh scripts/release.sh; do bash -n $$f || exit 1; done

smoke: panel/vendor/autoload.php
	tests/integration/smoke.sh
	tests/integration/desktop.sh
	tests/integration/profiles.sh

e2e: panel/vendor/autoload.php
	tests/e2e/run.sh

upgrade-test: panel/vendor/autoload.php
	tests/integration/upgrade.sh

dev:
	scripts/dev.sh

release:
	scripts/release.sh

panel/vendor/autoload.php:
	cd panel && composer install --no-interaction

clean:
	rm -rf dist .dev panel/storage/.phpunit.cache
