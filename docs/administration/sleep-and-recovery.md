# Sleep, recovery and the local environment card

## Sleep and recovery (Server → Sleep and recovery)

A laptop that sleeps comes back with a new network address, stopped timers and
sometimes a crashed service. NimVor notices the wake-up and, **only if you turn
it on**, puts its own surroundings back in order.

- **Noticing is always on and only records.** The agent compares the wall clock
  (which keeps running while the computer sleeps) with its monotonic clock
  (which does not). A gap of 30 seconds or more is a wake-up. No desktop
  service or D-Bus is needed. A busy computer that merely stalls is not mistaken
  for a sleep.
- **Automatic recovery is off by default.** When on, after waking it waits a
  few seconds for the network, follows the panel's address if it changed (the
  same reconcile as the network mode's DHCP follow), and, once a minute,
  restarts **failed** managed services.

### What it will and will not restart

- Only the web server, PHP-FPM, MariaDB/MySQL, PostgreSQL, Redis/Valkey,
  Memcached and MongoDB. Never SSH, the panel, a website's own programs or
  anything else.
- Only a unit in the **failed** state (crashed, or out of start attempts). A
  service you stopped yourself is "inactive" and stays stopped.
- Only units enabled at boot.
- At most **three restarts an hour** for each unit; then it records that it
  gave up and stops.
- The web server only when its configuration passes `nginx -t`.

*Check and recover now* does the same once, even with automatic recovery off.
Everything it does is listed on the page.

## Local environment card (Dashboard)

An optional dashboard widget (hidden until you add it from the widget
library): how the panel is reached (mode, addresses, certificate and local CA),
the machine's addresses, local domains and how many resolve, the mail inbox,
anything else listening on the panel's port, and what sleep recovery did. A
part that cannot be read is left out rather than guessed.

## Resource monitoring

CPU, memory, disk, load and network tiles, history, alerts and a disk-full
forecast already existed (Monitoring, the dashboard tiles) and are unchanged.

## Limits

- The wake-up detection is proven against a real clock step on a real host;
  an actual suspend of a laptop has not been tested.
- Recovery depends on systemd; without it nothing is restarted.
- Tested on Ubuntu 24.04 x86_64 (a real clock step; the service logic with a
  simulated systemd).
