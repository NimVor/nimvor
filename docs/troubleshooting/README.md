# Troubleshooting

### "The NimVor agent is not reachable"
- `systemctl status nimvor-agent` and `journalctl -u nimvor-agent -n 50`.
- The socket must exist: `ls -l /run/nimvor/agent.sock` → `srw-rw---- root nimvor`.
- The panel user must be in the socket group: `id nimvor`.

### "The panel could not authenticate with the NimVor agent"
- Both sides must read the same `/etc/nimvor/agent.token` (0640 root:nimvor).
- After rotating the token restart both services.
- The agent log shows `rejected request with invalid token` or
  `rejected connection from unauthorised local user` with the UID.

### Agent does not start: "token file must not be world-readable"
`chmod 0640 /etc/nimvor/agent.token`.

### I cannot sign in
- After 5 failures for a user (or 10 from an IP) sign-in is locked for 15 minutes.
- Reset a password: `sudo nimvor user:password <user>`.
- Signing in over plain HTTP from a non-localhost address with
  `secure_cookie => true` fails silently in browsers — use the SSH tunnel or HTTPS.

### A website is missing from the list
- Catch-all server blocks (`server_name _`) are counted, not listed.
- Check *Discovery → Discovery notes*: includes outside `/etc/nginx`,
  unreadable or unparsable files are reported there.
- Sites in `sites-available` that are not enabled are shown as *disabled*.

### Databases show "data directory is not readable"
The agent needs `CAP_DAC_READ_SEARCH` (granted by the shipped unit). If you
run it manually as a non-root user, schemas cannot be listed.

### An error page shows a reference code
Search the panel log for it: `grep <REFERENCE> /var/log/nimvor/panel.log`.

## Component installation fails

See [Package management and component installation](../architecture/package-management.md): the queue window and the job log show the diagnosis (category, package, the package manager's own output) and what NimVor already tried.

### The graphical login fails after installing NimVor on a desktop
Symptoms: after a restart GNOME shows "Oh no! Something has gone wrong", or the
login screen returns to itself; `journalctl -b -u gdm` reports that the session
could not be registered and child processes were terminated.

Cause found in NimVor 2.15.7 and earlier: the *full* server profile turned on
**Shell Fork Bomb Protection**, `/etc/security/limits.d/90-nimvor-forkbomb.conf`
(`1000: soft nproc 200`, `1000: hard nproc 300`). It caps the processes **and
threads** of every account from UID 1000, which includes the first desktop
user; the graphical session (the shell, the browser, the file and sound
services) needs more, so starting new ones fails with "Resource temporarily
unavailable". Check: `ls /etc/security/limits.d/` and
`journalctl -b -1 | grep -iE "nproc|Resource temporarily unavailable|fork"`.

Recover from a text console (Ctrl+Alt+F3) or the recovery menu:

```
sudo mv /etc/security/limits.d/90-nimvor-forkbomb.conf /root/
sudo reboot
```

Updating to NimVor 2.16 or later (`sudo nimvor update`) does this on a desktop
and no longer applies server hardening there (see
[Desktops and laptops](../installation/README.md#desktops-and-laptops)).
If the file is not there, look at the other things a server profile changes:
`/etc/sysctl.d/90-nimvor-hardening.conf`, `sudo nft list ruleset`,
`ufw status`, and `apt list --installed 2>/dev/null | grep -i nimvor`; and send
the journal lines above.
