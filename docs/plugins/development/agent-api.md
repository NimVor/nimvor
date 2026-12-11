# The Agent API

The **agent** is the privileged program on the server. The panel talks to it, and so can a plugin, through `$ctx->agent()`. The agent offers **named actions** only. There is no endpoint that runs a command or reads an arbitrary file.

```php
$info = $ctx->agent()->call('system.info');
echo $info['system']['hostname'];
```

## Calling an action

```text
$ctx->agent()->call(string $action, array $params = [], ?int $timeoutSeconds = null): mixed
```

| Parameter | Meaning |
|---|---|
| `$action` | The action's name, lowercase, parts separated by dots (`system.info`). A name in any other form throws `InvalidArgumentException`. |
| `$params` | The action's input as an array. It is sent as JSON. Leave it out for actions with no input. The agent **rejects unknown fields** (`invalid_params`). |
| `$timeoutSeconds` | How long to wait. The default is 30 seconds. |
| Returns | The `data` of the answer: usually an array; `null` if the action returns nothing. |

## The answer

Actions return JSON. For example `system.info` returns:

| Key | Type | Meaning |
|---|---|---|
| `agent_version` | string | The agent's version. |
| `os` | object | The operating system the agent detected. |
| `system.hostname` | string | |
| `system.kernel` | string | |
| `system.architecture` | string | |
| `system.cpu` | object | CPU model and counts. |
| `system.uptime_seconds` | float | |
| `system.boot_time` | string | ISO 8601. |
| `system.timezone` | string | |
| `system.interfaces` | list | `{name, mac, up, addresses[]}` per network interface. |

The shape of each action's answer belongs to that action. There is no machine-readable schema for the answers or for the parameters (see [Limits](reference.md#limits-and-things-that-are-not-available)); read what an action returns by calling it on a test server and looking at the array.

## Read and write actions

Every action is either **read-only** or **mutating** (it changes the server).

- Read-only actions always work.
- Mutating actions are refused with the error code `write_disabled` unless the agent runs in **write mode** (`allow_write_actions`). A read-only installation can still run every plugin that only reads.

The list of all actions, each marked read or write, is in [Agent actions](agent-actions.md). A running agent can also list its own: `$ctx->agent()->call('agent.actions')` returns `[{name, description, mutating, enabled}, …]`, where `enabled` says whether the action may run right now (a mutating action is `enabled: false` in read-only mode).

Some actions start a background job and return a job id; follow it with `jobs.get` (`['id' => $jobId]`) and read its output with `jobs.log`.

## Errors

A failed call throws `NimVor\Agent\AgentException`:

```php
use NimVor\Agent\AgentException;

try {
    $info = $ctx->agent()->call('system.info');
} catch (AgentException $e) {
    $message = $e->getMessage();   // written for people: safe to show
    $code = $e->errorCode();       // for your code: see the table
}
```

| `errorCode()` | Meaning |
|---|---|
| `write_disabled` | The action changes the server and the agent is in read-only mode. |
| `unknown_action` | This agent does not have that action (a version mismatch). |
| `invalid_params` | The input has a missing, wrong or unknown field. |
| `not_found`, `conflict`, `failed` | The action ran and reports a problem; `getMessage()` says what. |
| `timeout` | The action took longer than the timeout. |
| `unauthorized` | The panel's token was not accepted (a configuration problem). |
| `agent_unavailable`, `agent_timeout`, `agent_bad_response`, `agent_token_missing`, `agent_forbidden`, `agent_pin_mismatch` | The agent could not be reached or answered badly. |

`$e->details()` returns extra text from the agent, if any. `$e->reason()` and `$e->remedy()` hold a longer explanation for some errors.

## What you can and cannot do

- A plugin can call **any existing named action**, read or write. A plugin has the panel's authority: if the agent is in write mode, a plugin can, for example, create or delete websites, change the firewall and manage services. Install only plugins you trust (see [the security model](security.md)).
- A plugin **cannot** add actions, run commands, read arbitrary files, or reach the agent's socket directly in any way other than the panel's client.
- Servers other than the local one are reached the same way (the panel's client chooses the server); a plugin gets the panel's current server.

Never document or rely on an action name you have not seen in [Agent actions](agent-actions.md): an action that does not exist fails with `unknown_action`.

## Example: show uptime and the services' state

```php
$ctx->route('GET', '/', function (Request $request) use ($ctx): Response {
    $info = [];
    $services = [];
    $error = null;
    try {
        $info = (array) $ctx->agent()->call('system.info');
        $services = (array) $ctx->agent()->call('services.status');
    } catch (AgentException $e) {
        $error = $e->getMessage();
    }
    return $ctx->render('index', ['info' => $info, 'services' => $services, 'error' => $error]);
}, 'plugin.my-plugin.view');
```
