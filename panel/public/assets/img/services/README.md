# Service logos

PNG renderings (256 × 256, transparent) of the marks of the software NimVor manages, used by `View::logo()` on the Software
tiles, chips, application-type cards and window titles, so a card says "Nginx" with Nginx's own mark.

| File | Software | Source |
|---|---|---|
| php.png, mariadb.png, mongodb.png, postgresql.png, redis.png, nodejs.png, python.png | PHP, MariaDB, MongoDB, PostgreSQL, Redis, Node.js, Python | [devicon](https://github.com/devicons/devicon) 2.16.0 (MIT licence), `*-original.svg`, rendered to PNG |
| nginx.png | Nginx (the "N" mark, in its green) | [Simple Icons](https://github.com/simple-icons/simple-icons) 11.14.0 (CC0), rendered to PNG |
| letsencrypt.png | Let's Encrypt (certbot, certificates) | supplied by the project owner |
| memcached.png | Memcached | supplied by the project owner |
| dns.png | DNS server | supplied by the project owner (generic icon, not a project mark) |
| malware.png | Malware scanner (ClamAV) | supplied by the project owner (generic icon, not a project mark) |
| fail2ban.png | Brute-force protection (fail2ban) | supplied by the project owner (generic icon, not a project mark) |
| ftp.png | FTP server | supplied by the project owner (generic icon, not a project mark) |
| mail.png | Mail server | supplied by the project owner (generic icon, not a project mark) |
| firewall.png | Firewall | supplied by the project owner (generic icon, not a project mark) |

The eight files marked "supplied by the project owner" (letsencrypt, memcached, dns, malware, fail2ban, ftp, mail, firewall) were taken by the project
owner from [Dashboard Icons](https://dashboardicons.com/icons) and [Flaticon](https://www.flaticon.com/), then square-padded and
scaled to 256 × 256. Two things to keep straight:

- Dashboard Icons collects the logos of software projects; each logo stays the mark of its owner and is shown here only to name
  the software (see below).
- Flaticon's free licence asks for **attribution to the icon's author** on each icon and has conditions on redistributing the
  files themselves. The author credit of each Flaticon icon is **not recorded yet**: add a line per icon here (file, author,
  link to its page) and re-check Flaticon's current terms before a release that ships these files.

The marks and names belong to their projects and owners. They are shown only to identify the software NimVor installs and
manages (nominative use) and say nothing about endorsement. Software without a logo here keeps an ordinary icon; add a logo only when its licence allows redistribution, and list it above.

To add one: put `NAME.png` here and map the panel's id for it in `View::LOGOS` (`app/View/View.php`).
