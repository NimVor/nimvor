# Contributing to NimVor

Thank you for helping. NimVor runs with root-level consequences on real
servers, so contributions are held to a high safety bar. Please read this
whole page before opening a pull request.

## Getting started

```bash
scripts/dev.sh        # agent (on the fixture server) + panel on http://127.0.0.1:8090
make lint test smoke  # everything CI runs
```

See [docs/development](docs/development/README.md) for the code layout and
conventions.

## Engineering rules (mandatory)

1. **Never break existing websites.** Every change to the host follows
   *Detect → Backup → Validate → Apply → Verify*, with rollback on failure.
2. **No arbitrary command execution.** The panel never shells out. The agent
   runs only binaries in the `execx` allowlist, with fixed argument shapes and
   no shell. New capabilities are new, named agent actions.
3. **Never trust paths.** Use `filesystem.Root` in the agent; validate and
   confine every user-supplied path.
4. **Never reload an invalid configuration.** Generate → validate
   (e.g. `nginx -t`) → reload, keeping the previous working file.
5. **Idempotency.** Running an action twice must not corrupt anything.
6. **Never expose secrets** in responses, logs or audit records. Use the
   redaction helpers (`logging.Redact`, `Redactor`).
7. **Audit** every privileged or destructive action.
8. **Mark modifying agent actions `Mutating: true`** so they stay behind the
   `allow_write_actions` gate.
9. **Users see friendly errors** (what failed, why, what to do); technical
   details go to the logs.
10. **Original work only.** Do not copy code, UI, assets or wording from other
    control panels.

## Licence and your contributions

NimVor is licensed under the [Apache License 2.0](LICENSE). There is no
Contributor License Agreement to sign. Instead the licence itself applies, as
its section 5 says: unless you state otherwise, any contribution you
deliberately submit for inclusion is licensed under the Apache License 2.0,
without additional terms.

- **Patents (section 3).** By contributing you grant everyone who uses NimVor a
  perpetual, royalty-free licence to any of your patents that your contribution
  necessarily infringes. If you sue someone claiming that NimVor infringes a
  patent, the patent licence you were given ends.
- **Only submit what you may.** The code must be your own work, or come from a
  project whose licence is compatible with Apache 2.0 (MIT, BSD, ISC, Apache 2.0,
  CC0). **Do not copy code, assets, wording or UI from GPL, AGPL, LGPL or
  proprietary software**, including other control panels. If you add a
  third-party file or dependency, keep its licence text and add it to `NOTICE`.
- **Sign off (optional but welcome).** Add `Signed-off-by: Your Name <you@example.org>`
  (`git commit -s`) to say you wrote the change or have the right to submit it.
- **Your copyright stays yours.** Keep the notices in files you change; do not
  remove other people's.
- The NimVor name and logo are not covered by the code licence; see
  [TRADEMARKS.md](TRADEMARKS.md).

## Pull requests

- One logical change per PR, with tests. Parsers need fixture-based tests;
  panel features need unit/integration tests and, for pages, an HTTP test.
- Document new features in `docs/` and add a line to `CHANGELOG.md`.
- Describe any operation that touches the host in the PR, including how it
  is validated and how it rolls back.
- A new page goes in a menu (`app/View/Navigation.php`; `searchOnly()` for pages reached from another page) so the search finds it, and gets a line in `NewFeatures::SINCE` so it is marked "New" after the update that brings it.
- `make lint test smoke` must pass.
- Keep the change focused and readable: no unrelated reformatting, no dead code,
  no secrets, and friendly error messages for people (technical detail goes to logs).
- A maintainer reviews every PR. Be ready to change it; small, well-tested PRs
  are merged fastest.

## Style

- **Go:** `gofmt`, small packages under `internal/<domain>`, `context.Context`
  on anything that can block, `log/slog` structured logging, stdlib first (the one exception is the vendored pgx PostgreSQL driver, see docs/architecture).
- **PHP:** PSR-12, `declare(strict_types=1)`, constructor injection, thin
  controllers, repositories for SQL, services for behaviour. Escape all output
  with `e()`. No inline `<script>`/`style` (the CSP forbids them).
- **Commits:** imperative subject line (≤ 72 chars), body explaining *why*.
