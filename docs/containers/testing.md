# Testing

| What | Command | Needs |
|---|---|---|
| Panel | `cd panel && vendor/bin/phpunit --no-coverage --filter 'Container\|Compose'` | PHP |
| Agent | `cd agent && go test ./internal/containers` | Go |
| Real runtime | `cd agent && go test -tags realhost -run TestRealHostContainerLifecycle ./internal/containers` | root and Docker |
| Everything | `make lint test smoke` | |

The panel tests use a simulated agent. The real-runtime test deploys a tenant application, limits it, resizes it,
backs it up, restores it, undoes a failed update, copies a backup to a folder storage and recovers from it. CI runs it
on virtual machines when the head commit contains `[full ci]`.
