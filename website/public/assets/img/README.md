# Icons of services, applications and add-ons

`services/`, `apps/` and `addons/` hold one 192 × 192 PNG tile per entry of the catalogues (`content/services.php`, `apps.php`,
`addons.php`), shown by `partials/service-mark.php` (`View::catalogIcon()`), so every product says its own name with its own icon.
A tile is one of three kinds:

| Kind | Where it comes from |
|---|---|
| Project mark | The mark of the software, drawn on a light tile so dark marks stay visible. From [Simple Icons](https://github.com/simple-icons/simple-icons) 11.14.0 (CC0 1.0) or [devicon](https://github.com/devicons/devicon) 2.16.0 (MIT). Recorded in `/credits`. |
| Own glyph | A simple line icon drawn for this site on the site's violet-blue gradient: the add-ons (they are NimVor's own features, not other projects) and a few services (DNS, email, firewall, Fail2ban, streaming). |
| Own initials | The software's initials on the same gradient, for projects whose mark is not in an open-licensed set. |

The marks and names belong to their projects and owners. They are shown only to identify the software NimVor installs and manages
(nominative use) and say nothing about endorsement. Icons of the NimVor panel that came from Flaticon or Dashboard Icons are not used
here until their authors' credits are recorded.

To add or change one: render a 192 × 192 PNG named after the entry's slug and put it in the matching folder. A missing file falls back
to the site's generic icon, so nothing breaks while it is being made. `tests/Http/CatalogIconsTest.php` lists the entries that have none.

The own-glyph and own-initials tiles of services that have no project mark (the mail and DNS programs, the certificate authorities, the security
features and others) are drawn by `scripts/make-catalog-icons.php` from the repository root; it draws only the tiles that do not exist yet
(`--force` draws all of them again). The ModSecurity, Anti-intrusion and Roundcube service tiles are copies of the add-ons' tiles.
