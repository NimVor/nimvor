# Developer tools: Git checkout and Python environments

Two things a developer needs on a website, both run **as the website's own
account** (never as root), through the agent.

## Git checkout (website → Git)

Once a repository is connected and deployed, the *Checkout* card shows the
real state of the folder on the server:

- the current branch, what it tracks and how far ahead or behind it is,
- the changed and new files (up to 200),
- the remotes (a user name, password or token in a remote URL is **never
  shown**),
- local and remote branches with their last commit, and the recent history.

Buttons: **Fetch** (brings the remote's branches up to date; no file changes),
**Pull** (fast-forward only, enabled when the branch is behind; refused with
uncommitted changes, never a merge or rebase) and **Switch** to another branch.
Switching is refused while tracked files have uncommitted changes unless you
tick *Discard changes*; a remote-only branch is checked out as a tracking
branch.

A deployment always puts the website back on the deployment branch, so
switching is for trying something on the server, not for staying on it.

Git runs with hooks off, the file/ext transports refused, the file system
monitor off and only https and ssh remotes. Cloning, deploy keys, webhooks and
rollback are the existing deployment features.

## Python environment (website → Python)

For a Python website, the *Python environment* card manages a `.venv` in a
project folder (default: the Git checkout's folder, else the website folder):

- **Create** with the system's Python 3 or a NimVor-managed runtime
  (Runtimes). On Debian and Ubuntu the `python3-venv` package is needed; the
  page says so when it is missing.
- **Install** packages by plain name with an optional version
  (`flask==3.0.0`, `requests`) or from a requirements file **inside the
  project**. A package request can never be a pip option (`--index-url`, `-e`,
  URLs and paths are refused); a requirements file is the project's own file,
  read with the account's permissions like any code it runs.
- The installed packages are listed; **Remove** one, or **delete** the whole
  environment (project files are never touched).
- Workers can run the environment's own interpreter
  (`<project>/.venv/bin/python`).

Installs run as a job with a log, so a long build can be followed.

## Limits

- Node.js version management and Composer already exist elsewhere
  (Runtimes, the PHP pages); no per-project npm panel yet.
- pip needs network access from the server; a private index goes in the
  project's own requirements file.
- Tested on a real host (a real account, real `git`, a real `venv` and a local
  wheel) on Ubuntu 24.04 x86_64. A fetch from a reachable remote and a
  successful pull are covered by unit tests only, because NimVor's git
  refuses the file and git transports a local test remote would need.
