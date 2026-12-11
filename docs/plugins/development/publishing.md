# Packaging and publishing

To get a plugin into every NimVor panel's **Plugin store** you submit it at nimvor.com. A reviewer reads it, the maintainer signs the catalog, and administrators install it from their panels. Third-party plugins must pass this review and signing before they appear in the trusted catalog.

## Prepare the folder

The folder's name is the plugin's name. Check:

- `plugin.json` is valid and complete: `name` (same as the folder), `title`, `version` as `X.Y.Z`, `description`, `author`, `license`, the permissions, and any store fields ([the manifest](manifest.md)).
- `plugin.php` exists and returns a function; `auth.php` exists if the manifest has `auth` or a price.
- No hidden files (`.git`, `.env`, `.DS_Store`), no symbolic links, no `..` in paths. The store refuses them.
- At most **500 files** and **20 MB unpacked**; the packed file is at most **5 MB**.
- No test data, no secrets, no editor backups.

## Create the archive

The archive may be a `.tar.gz` (recommended), a `.zip`, or a plain `.tar`; the store keeps and signs one form, a `.tar.gz`, so a zip is converted. **`.tar.xz` is not accepted.** The folder goes **inside** the archive, or its files at the top; both work.

```bash
cd /path/to
tar czf my-plugin-1.0.0.tar.gz my-plugin
# or
zip -r my-plugin-1.0.0.zip my-plugin
```

Name the file `<name>-<version>.tar.gz`. (The name of the file you upload is not used; the plugin's name and version come from `plugin.json`.)

A zip is read entry by entry; links, device files, encryption, zip64, absolute or `..` paths, backslash paths and files whose size or checksum do not match what the zip declares are refused. macOS's `__MACOSX` and `.DS_Store` are skipped.

## Versions

- Every submission has a **higher version** than your last one for that plugin: `1.0.0`, then `1.0.1`. The store refuses the same or a lower number.
- A new version needs a **"what is new"** text (up to 2000 characters), shown in the store.
- A new version **without** pictures keeps the icon and screenshots of the previous one; pictures you add replace them.
- Updates keep the plugin's settings, tables and authentication. They replace the files.

## Submit

1. Sign in at nimvor.com and open **My plugins**, then **Submit a plugin**.
2. Upload the archive.
3. Optionally: an **icon** (square PNG, JPEG or WebP, 64 to 512 pixels, at most 150 KB), up to four **screenshots** (400×250 to 3000×3000 pixels, at most 1 MB each; real screenshots of the plugin in a panel), a link to the code (https), and the lowest NimVor version the plugin needs. SVG is not accepted.
4. Press **Submit for review**.

The site checks the archive with the same rules the agent applies when it installs it, shows the reviewer the files and a list of risky code patterns it found, and tells you at once if something is wrong. You may submit at most five times a day.

## Review and approval

A reviewer reads the code and either approves it or rejects it with a note (you see it under **My plugins**). They look for what the plugin does versus what it says, and for risky behaviour: running commands, `eval`, undeclared network access, writes outside the plugin's folder, calls that change the server, and, for a licensed plugin, what `auth.php` sends and where. Say plainly in your description what the plugin contacts.

## Signing and publication

Approval alone publishes nothing. The maintainer then signs the catalog **on their own computer** with a secret key that is never on the website: the signer loads every approved archive, checks it against what was approved, and signs after a typed confirmation. The site accepts only a catalog whose signature verifies and whose every entry is exactly an approved submission. After that the plugin is on nimvor.com/plugins and in every panel's store (a panel refreshes its list when an administrator presses **Refresh**).

## What administrators see

On the plugin's card: its icon, its price in US dollars or **Free**, a green **Installed** ribbon once installed and an **Update** marker when you publish a higher version. In its details window: your screenshots in a slider, the description, what is new, the category and tags, the licence, the size, the NimVor version it needs, its checksum, and **Install**, **Update** or **Uninstall**. A licensed plugin shows its authentication form after it is installed.

## Test before you submit

1. Install it by hand on a test panel (copy the folder to `/opt/nimvor/plugins/` as root; see [Getting started](getting-started.md)).
2. Walk through every page as an administrator and as a user with only the `view` permission.
3. Pack it exactly as you will submit it, unpack the archive somewhere, and run that copy.
4. Check the permissions of the unpacked files: no file writable by group or others (`chmod -R go-w`).
