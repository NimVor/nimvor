<?php

return [
    [
        'id' => 'where-is-the-source-code',
        'q' => 'Where is the source code?',
        'a' => <<<'MD'
On GitHub at [NimVor/nimvor](https://github.com/NimVor/nimvor), under the MIT licence.
MD,
        'related' => [['Community', '/resources/community']],
        'keywords' => 'github repository licence mit open source',
        'check' => '',
    ],
    [
        'id' => 'report-a-problem',
        'q' => 'How do I report a problem?',
        'a' => <<<'MD'
See [Known problems](/resources/problems) first: it lists what has been reported and what is fixed, read from the project's issues on GitHub. If yours is not there, open an issue on GitHub with the NimVor version (`sudo nimvor version`), your operating system, what you expected and what happened. For a quick check of the installation, include the output of `sudo nimvor doctor`, and the relevant lines from `journalctl -u nimvor-agent` or `journalctl -u nimvor-panel`.

Do not post secrets (passwords, tokens, the backup key) in an issue, and do not report a security problem in public: see [How do I report a vulnerability?](#report-a-vulnerability).
MD,
        'related' => [['Known problems', '/resources/problems'], ['Troubleshooting', '/docs/troubleshooting']],
        'popular' => true,
        'keywords' => 'bug issue github support',
        'check' => '',
    ],
    [
        'id' => 'can-i-contribute',
        'q' => 'Can I contribute?',
        'a' => <<<'MD'
Yes. Keep each change small, with a test, and describe how it is validated and rolled back. NimVor is original work: do not copy code, interface or wording from other panels.

Pull requests need one logical change each, tests (fixture tests for parsers, an HTTP test for a panel page), documentation in `docs/` and a line in `CHANGELOG.md`, and `make lint test smoke` must pass. Read [CONTRIBUTING](/docs/contributing) before you start.
MD,
        'related' => [['Contributing', '/docs/contributing'], ['Development', '/docs/development']],
        'check' => '',
    ],
    [
        'id' => 'nimvor-team-do-the-work',
        'q' => 'Can the NimVor team do the work for me?',
        'a' => <<<'MD'
Yes, migrations, installs and custom work are offered as build services.
MD,
        'related' => [['Build services', '/resources/build-services']],
        'keywords' => 'paid help consulting hire migration service',
        'check' => '',
    ],
    [
        'id' => 'report-a-vulnerability',
        'q' => 'How do I report a vulnerability?',
        'a' => <<<'MD'
Privately, never in a public issue. On the NimVor repository on GitHub open the **Security** tab and choose **Report a vulnerability** (GitHub's private reporting). Include the affected versions, steps to reproduce and the impact.

The security policy aims to acknowledge a report within 3 working days and to publish a fix or mitigation within 30 days, coordinating disclosure with the reporter. Only the latest release is supported, so check your version first and update with `sudo nimvor update`.
MD,
        'related' => [['Security policy', '/docs/security-policy']],
        'popular' => true,
        'keywords' => 'security disclosure cve private report',
        'check' => '',
    ],
    [
        'id' => 'build-and-test-locally',
        'q' => 'How do I build and test NimVor locally?',
        'a' => <<<'MD'
From a checkout of the repository:

```bash
$ scripts/dev.sh          # agent (on a fixture server) + panel on http://127.0.0.1:8090
$ make build              # builds the agent into dist/nimvor-agent
$ make lint test smoke    # what CI runs
```

`scripts/dev.sh` keeps its state in `.dev/` (not committed) and runs the agent against a miniature fake Ubuntu server, so nothing on your machine is changed; sign in as `admin` with the password given in the development guide. Run the agent's tests from `agent/` with `go test -race ./...` and the panel's from `panel/` with `vendor/bin/phpunit --no-coverage` (run single test files while you iterate). The agent needs Go 1.24 and the panel PHP 8.3 or newer with Composer.

CI runs the quick jobs on every push; the virtual-machine matrix (several operating systems) runs by hand, for commits marked `[full ci]` and before every release.
MD,
        'related' => [['Development guide', '/docs/development'], ['Contributing', '/docs/contributing']],
        'keywords' => 'make test dev.sh phpunit go test fixture ci',
        'check' => 'Go 1.24 and PHP 8.3+ come from the repository agent instructions (AGENTS.md), not from docs/development.',
    ],
    [
        'id' => 'repository-layout',
        'q' => 'How is the repository laid out?',
        'a' => <<<'MD'
- `panel/` is the control plane: a PHP web application (custom MVC, SQLite). It never runs shell commands.
- `agent/` is the Go service that runs on the managed server and carries out named actions (`internal/<domain>/` per area, the API description in `api/openapi.yaml`).
- `installer/` has `install.sh`, `update.sh`, `upgrade.sh`, `uninstall.sh`, the systemd units and the default configuration.
- `website/` is this website (nimvor.com), including these guides and answers.
- `plugins/` holds an example plugin; `docs/` the project documentation; `scripts/` developer tooling; `tests/` cross-component tests (smoke, upgrade); `storage/` notes on where runtime state lives.
MD,
        'related' => [['Development guide', '/docs/development'], ['Architecture', '/docs/architecture']],
        'check' => 'The website/ entry is not listed in the README layout table; it was confirmed from the directory itself.',
    ],
    [
        'id' => 'named-agent-actions',
        'q' => 'What does "named agent actions only" mean?',
        'a' => <<<'MD'
It is NimVor's central safety rule. The panel never runs commands. Whenever it needs something done on the server, it asks the agent for a named action, such as `discovery.php`, and the agent does exactly that action and nothing else.

- The agent has no shell. It runs only allowlisted programs with fixed argument shapes.
- Every path a user gives is confined to a folder it may touch.
- Actions that change anything are marked as mutating and stay behind a write gate (`allow_write_actions`).
- Changes follow detect, back up, validate, apply, verify, with rollback on failure, and are audited.

A new capability therefore means a new named action, registered in the agent with strict parameters, tests and an entry in `agent/api/openapi.yaml`. The panel talks to the agent over a local Unix socket with a token (or pinned TLS for a remote server).
MD,
        'related' => [['The agent', '/docs/agent'], ['Architecture', '/docs/architecture'], ['Contributing', '/docs/contributing']],
        'keywords' => 'agent actions allowlist execx write gate no shell architecture',
        'check' => 'Pinned TLS for remote servers comes from the repository instructions and docs/installation (remote access); the Unix socket and token are in docs/troubleshooting.',
    ],
    [
        'id' => 'write-a-plugin',
        'q' => 'How do I write a plugin?',
        'a' => <<<'MD'
A plugin adds pages, sidebar entries and event listeners to the panel. It lives in `/opt/nimvor/plugins/<name>/` with a `plugin.json` manifest (name, title, version, description, author, license and permissions named `plugin.<name>.<something>`), a `plugin.php` that returns a function taking a `PluginContext`, and templates in `views/`.

```php
return function (NimVor\Plugins\PluginContext $ctx): void {
    $ctx->route('GET', '/', fn ($request) => $ctx->render('index', ['x' => 1]), 'plugin.my-plugin.view');
    $ctx->nav('My plugin', 'puzzle', '/', 'plugin.my-plugin.view');
    $ctx->on('website.created', function (array $payload): void { /* ... */ });
};
```

An administrator installs the plugin on disk as root (it cannot be uploaded through the web interface) and enables it under **Administration → Plugins**. Plugins can call the same named agent actions as the panel and nothing more on the server.

> [!WARNING]
> Inside the panel an enabled plugin is fully trusted: it runs with the panel's rights and can read the panel database and the agent token. Enable only code you have reviewed.

See the plugin guide and `plugins/example-status` in the repository for a complete example.
MD,
        'related' => [['Plugins guide', '/docs/plugins'], ['Development guide', '/docs/development']],
        'keywords' => 'plugin.json extension addon develop hook events',
        'check' => '',
    ],
    [
        'id' => 'releases-and-versioning',
        'q' => 'How do releases and versioning work?',
        'a' => <<<'MD'
NimVor uses [Semantic Versioning](https://semver.org/) and keeps its changelog in the Keep a Changelog format. Changes are recorded under `## [Unreleased]` in the [changelog](/docs/changelog) as they are made, then move under the new version and date when it is released. The installed version is in the `VERSION` file and `sudo nimvor version` prints it.

Releases are tagged `v<version>` (for example `v2.17.2`); pushing such a tag runs the full CI first, including the virtual-machine matrix. `scripts/release.sh` builds the release archives for amd64 and arm64 with a prebuilt agent and a `SHA256SUMS` file. The [Releases page](/resources/releases) lists every version and what changed, and `sudo nimvor update` installs the newest one.
MD,
        'related' => [['Releases', '/resources/releases'], ['Changelog', '/docs/changelog']],
        'keywords' => 'semver tag changelog version release archive',
        'check' => 'The tag name format v<version> is taken from the CI note ("v* tag") and the release script; the manual steps maintainers take to publish a release were not verified.',
    ],
    [
        'id' => 'code-of-conduct',
        'q' => 'Is there a code of conduct?',
        'a' => <<<'MD'
Yes. In short: be respectful, give constructive feedback about code and not people, be patient with newcomers and credit others' work. Harassment, insults, personal attacks and publishing others' private information are not accepted. It applies in issues, pull requests, discussions and chat. Problems are reported privately to the maintainers through the contact on the repository owner's GitHub profile. Read the full [Code of conduct](/docs/code-of-conduct).
MD,
        'related' => [['Code of conduct', '/docs/code-of-conduct']],
        'check' => '',
    ],
    [
        'id' => 'rest-api-reference',
        'q' => 'Where is the REST API reference?',
        'a' => <<<'MD'
In the [API reference](/api-reference) on this website, with every endpoint's parameters, examples and errors. It is generated from the OpenAPI description that every panel also serves at `/api/v1/openapi.json`.

The API is for administrators and resellers. Create a token under **Profile → API tokens**; it is shown once, and you choose what it may do. Then send it as a bearer token:

```bash
$ curl -s -H "Authorization: Bearer nimvor_..." https://panel.example.com/api/v1/websites
```

Calls are limited to 120 requests per minute per token. The agent's own API (local only, over a Unix socket) is described in `agent/api/openapi.yaml` in the repository.
MD,
        'related' => [['REST API docs', '/docs/api'], ['API reference', '/api-reference'], ['REST API feature', '/features/api']],
        'keywords' => 'openapi swagger token bearer rest endpoint',
        'check' => '',
    ],
    [
        'id' => 'ask-for-a-feature',
        'q' => 'How do I ask for a feature?',
        'a' => <<<'MD'
Open an issue on [GitHub](https://github.com/NimVor/nimvor/issues) (the Problems page links to **Report a problem on GitHub**). Describe what you want to do, not only the button you imagine: which server, which service, what you do today and what goes wrong. Search the existing issues and the [changelog](/docs/changelog) first, because it may exist already. A feature that changes the host should say how it can be validated and rolled back, which is how the project judges a change.

If you need it built for you, the team offers [build services](/resources/build-services).
MD,
        'related' => [['Build services', '/resources/build-services'], ['Known problems', '/resources/problems']],
        'keywords' => 'request suggestion roadmap idea enhancement',
        'check' => 'GitHub has no dedicated feature-request template in the repository (.github has no ISSUE_TEMPLATE); the advice to open a plain issue is a recommendation, not a documented process.',
    ],
];
