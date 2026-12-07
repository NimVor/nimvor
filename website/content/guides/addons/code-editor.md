---
title: Code editor add-on for NimVor
summary: Edit a website's files in the browser with syntax colouring, tabs, project-wide search and replace, file history and a PHP syntax check, all confined to the website's own folder.
updated: 2.16.1
applies: NimVor 2.16 · Ubuntu, Debian, AlmaLinux, Rocky Linux and RHEL 9
status: verified
related: web-terminal
---
The code editor is part of the panel's **File manager**. It opens a website's files in a CodeMirror 6 editor with tabs, a file tree, search across the whole site, a version history and a PHP syntax check. Nothing has to be installed.

## Overview

- Opens from the **File manager** of a website with the **Edit** button.
- Every file operation goes through the File Manager's API as the website's own account and stays inside the website's folder. Paths cannot escape it, symbolic links are not followed out, and names starting with `.nimvor-` are refused.
- Files up to 2 MB can be opened.
- The editor never runs your code. **Preview** simply opens the saved page on the website's own address.

## How NimVor integrates it

- The editor is CodeMirror 6, shipped with the panel (`panel/public/assets/vendor/code-editor/`) and loaded only on the editor page. It needs no external download, which keeps the panel's strict content security policy intact.
- Searching, replacing, history and the syntax check are named agent actions that run as the website's account.
- Writes are atomic, keep the file's permissions and the account as owner.

## Open the editor

:::steps
1. Open the website and choose **File manager** in its menu.
2. Select a file and press **Edit** in the toolbar.
3. The editor opens on that file. Open more files from the file tree, with **Quick open** (Ctrl+P) or by dragging a file onto the editor.
:::

![A website's File manager, with the Edit button in the toolbar](/assets/docs/panel-files.jpg)

## What you can do

- **Languages:** PHP (with HTML), HTML, CSS/SCSS/LESS, JavaScript, TypeScript, JSON, XML, YAML, SQL, Markdown, Bash, Python, Go, INI, Apache and Nginx configuration, and plain text. The language comes from the file name (`.htaccess`, `.env`, `nginx.conf` and so on) and can be changed from the status bar.
- **Editing:** line numbers, indentation, bracket matching, code folding, multiple cursors, find and replace (case, whole word, regular expression), go to line, comment toggling, word wrap, a minimap, sticky scroll and a light, dark or follow-the-panel theme. PHP completion is basic: keywords, common built-in functions, and variables and classes of the open file.
- **Tabs and tree:** several files open at once, an unsaved marker on the tab, a lazily loaded file tree (new file, new folder, rename, delete to the website's trash), breadcrumbs, a command palette (Ctrl+Shift+P) and a split view.
- **Toolbar buttons:** **Save** (Ctrl+S), **Save & close**, **Format**, **Syntax check**, **Find**, **History**, **Preview** and **Terminal** (the website's [web terminal](/addons/web-terminal), in a new tab).
- **Format:** JSON is reformatted; for other languages only whitespace is tidied. There is no PHP code formatter.

## Safe saving

- A save is refused when the file changed on disk since you opened it. The dialog offers **Reload from disk** (your version stays in its own tab), **Compare changes** and **Save my version anyway**.
- A file changed on the server while open is noticed when the window gets the focus again.
- Leaving with unsaved changes asks first. Optional **auto-save** runs 1.5 seconds after you stop typing.

## Syntax check for PHP

**Syntax check** runs `php -l` using the website's own PHP version (the CLI of the same minor version as its PHP-FPM pool). The text is sent on standard input, runs as the website's account (never root), without a `php.ini` and with a 10 second limit. It never runs your code. The setting **PHP syntax check before saving** in the editor's settings has three choices:

| Choice | What happens |
|---|---|
| Check and ask when it fails | the default |
| Check and show problems, never block | you can still save |
| Save without checking | no check |

PHP settings are not changed by the editor; they stay under the website's PHP & settings page.

## Search and replace in files

Press Ctrl+Shift+F or open the **Search** tab of the side panel. You can search the current file, open files, the folder of the open file, the document root, the whole website or a folder you type, as plain text or a regular expression, with file filters (such as `.php, *.js`) and left-out folders (default `vendor, node_modules, cache, .git`). The search is limited to 50,000 files, 2 MB per file, 1,000 matches and 20 seconds, and skips binary files and symbolic links.

**Preview replace** lists the files and lines a replacement would change without changing anything. You then replace only the files you tick. Each file's previous version is kept, and a file that changed while the replacement ran is skipped.

## File history

Before a file is overwritten from the editor, by a replace in files, or by a restore, its previous content is saved as a version in `.nimvor-history` inside the website's folder. That folder is outside the document root, owned by the account, mode 0600, and hidden from the File Manager. The **History** dialog compares any version with the editor, downloads it, or restores it (the current content is kept as a version first, so a restore can be undone). A renamed file starts with a new history.

Two settings under **Settings** (General group) control how much is kept:

| Setting | Default | Range |
|---|---|---|
| Code editor: versions kept per file | 10 | 1 to 100 |
| Code editor: keep versions (days) | 7 | 1 to 365 |

The newest version is always kept. Older ones are deleted when the file is next saved.

## Editor settings

Your editor settings (theme, font and size, tab size, spaces, wrap, minimap, sticky scroll, line numbers, folding, auto-save, format on save and the PHP check) are saved with your account and apply to every website.

## Security

- Customers reach only their own websites; the panel resolves the website from the URL.
- Content of files is only ever placed in the page as text.
- The history retention and the PHP version for the check are set by the panel, never taken from the browser.

## Troubleshooting

:::faq
### The file will not open
Files larger than 2 MB are not opened in the editor. Download it from the File manager instead.

### "Syntax check" is greyed out
It is for PHP websites with a PHP version set. Static and non-PHP websites have no check.

### My save was refused
The file changed on disk after you opened it. Use **Compare changes**, then **Reload from disk** or **Save my version anyway**.

### I saved the wrong thing
Open **History**, pick the earlier version and restore it.
:::

## Frequently asked questions

:::faq
### Can it break my site?
It can save a broken file, as any editor can. The PHP syntax check runs before saving by default, and the earlier version is kept in the history.

### Is it a full IDE?
No. PHP completion is basic and there is no PHP code formatter.

### Can it leave the website's folder?
No. All paths are confined to the website's folder by the agent.
:::
