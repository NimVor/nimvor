<?php
/**
 * The code editor of the File Manager: tabs, an explorer, project search, history and PHP tools around a CodeMirror 6
 * editor that loads when this page opens (the File Manager's own pages never load it).
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $site
 * @var string $path
 * @var string $folder
 * @var array<string, mixed> $prefs
 * @var array<string, mixed> $history
 */
$id = (int) $site['id'];
$back = $this->url('sites.files', ['id' => $id], ['path' => $folder]);
$docroot = ltrim(substr((string) $site['document_root'], strlen((string) $site['root'])), '/');
$isPhp = $site['kind'] === 'php' && (string) $site['php_version'] !== '';
?>
<?php $this->start(); ?><a class="btn btn-sm btn-outline-secondary" href="<?= e($back) ?>" data-fe-close><i class="bi bi-arrow-left"></i> File manager</a><?php $this->end('back'); ?>
<?php $this->start(); ?><i class="bi bi-code-slash me-1"></i><span class="font-monospace"><?= e($site['domain']) ?></span><?php $this->end('title'); ?>
<?php $this->start(); ?>
<div class="btn-group btn-group-sm" role="group" aria-label="Editor actions">
    <button type="button" class="btn btn-primary" data-ce-save title="Save (Ctrl+S)" disabled><i class="bi bi-save"></i> Save</button>
    <button type="button" class="btn btn-outline-primary" data-ce-saveclose title="Save and close this file" disabled>Save &amp; close</button>
    <button type="button" class="btn btn-outline-secondary" data-ce-format title="Format document (Alt+Shift+F)"><i class="bi bi-text-indent-left"></i> Format</button>
    <button type="button" class="btn btn-outline-secondary" data-ce-lint title="Check PHP syntax with this website's PHP version"<?= $isPhp ? '' : ' disabled' ?>><i class="bi bi-bug"></i> Syntax check</button>
    <button type="button" class="btn btn-outline-secondary" data-ce-find title="Find and replace (Ctrl+F)"><i class="bi bi-search"></i> Find</button>
    <button type="button" class="btn btn-outline-secondary" data-ce-history title="Earlier versions of this file"><i class="bi bi-clock-history"></i> History</button>
    <button type="button" class="btn btn-outline-secondary" data-ce-preview title="Open the saved page on the website"><i class="bi bi-box-arrow-up-right"></i> Preview</button>
    <a class="btn btn-outline-secondary" href="<?= e($this->url('sites.terminal', ['id' => $id])) ?>" target="_blank" rel="noopener" title="Terminal in this website's folder (opens in a new tab)"><i class="bi bi-terminal"></i> Terminal</a>
    <div class="btn-group btn-group-sm" role="group">
        <button type="button" class="btn btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More actions"><i class="bi bi-three-dots"></i></button>
        <ul class="dropdown-menu dropdown-menu-end" data-ce-more></ul>
    </div>
</div>
<?php $this->end('actions'); ?>

<div class="nim-ce" id="nim-ce"
     data-module="<?= e($this->asset('assets/vendor/code-editor/nim-code-editor.js')) ?>"
     data-api="<?= e($this->url('sites.files.api', ['id' => $id])) ?>"
     data-download="<?= e($this->url('sites.files.download', ['id' => $id])) ?>"
     data-phpinfo="<?= e($this->url('sites.files.phpinfo', ['id' => $id])) ?>"
     data-prefs-url="<?= e($this->url('files.editor.prefs')) ?>"
     data-edit-url="<?= e($this->url('sites.files.edit', ['id' => $id])) ?>"
     data-back="<?= e($back) ?>" data-files="<?= e($this->url('sites.files', ['id' => $id])) ?>"
     data-site="<?= (int) $id ?>" data-domain="<?= e((string) $site['domain']) ?>" data-docroot="<?= e($docroot) ?>"
     data-php="<?= $isPhp ? e((string) $site['php_version']) : '' ?>"
     data-path="<?= e($path) ?>"
     data-prefs="<?= e(json_encode($prefs, JSON_THROW_ON_ERROR)) ?>"
     data-history="<?= e(json_encode($history, JSON_THROW_ON_ERROR)) ?>">
    <div class="nim-ce-side" data-ce-side>
        <div class="nim-ce-sidetabs" role="tablist">
            <button type="button" class="btn btn-sm active" data-ce-sidetab="explorer" title="Files"><i class="bi bi-folder2-open"></i> Files</button>
            <button type="button" class="btn btn-sm" data-ce-sidetab="search" title="Search in files (Ctrl+Shift+F)"><i class="bi bi-search"></i> Search</button>
        </div>
        <div class="nim-ce-sidepane" data-ce-pane="explorer">
            <div class="nim-ce-sidebar-tools">
                <button type="button" class="btn btn-sm btn-link" data-ce-newfile title="New file"><i class="bi bi-file-earmark-plus"></i></button>
                <button type="button" class="btn btn-sm btn-link" data-ce-newfolder title="New folder"><i class="bi bi-folder-plus"></i></button>
                <button type="button" class="btn btn-sm btn-link" data-ce-refresh title="Refresh"><i class="bi bi-arrow-clockwise"></i></button>
                <button type="button" class="btn btn-sm btn-link" data-ce-reveal title="Show the open file in the tree"><i class="bi bi-crosshair"></i></button>
            </div>
            <div class="nim-ce-tree" data-ce-tree role="tree" aria-label="Website files"></div>
            <div class="nim-ce-recent small" data-ce-recent></div>
        </div>
        <div class="nim-ce-sidepane d-none" data-ce-pane="search">
            <form class="nim-ce-searchform" data-ce-searchform>
                <input class="form-control form-control-sm" type="search" name="q" placeholder="Search" aria-label="Search for" autocomplete="off">
                <input class="form-control form-control-sm" type="text" name="r" placeholder="Replace with" aria-label="Replace with" autocomplete="off">
                <div class="nim-ce-toggles">
                    <label title="Match case"><input type="checkbox" name="case"> Aa</label>
                    <label title="Whole words"><input type="checkbox" name="word"> ab</label>
                    <label title="Regular expression"><input type="checkbox" name="regex"> .*</label>
                </div>
                <select class="form-select form-select-sm" name="scope" aria-label="Where to search">
                    <option value="site">Whole website</option>
                    <option value="docroot">Document root</option>
                    <option value="dir">Folder of the open file</option>
                    <option value="open">Open files</option>
                    <option value="file">Current file</option>
                    <option value="custom">Folder I type…</option>
                </select>
                <input class="form-control form-control-sm d-none" type="text" name="dir" placeholder="folder, e.g. public_html/wp-content" aria-label="Folder to search">
                <input class="form-control form-control-sm" type="text" name="include" placeholder="Files, e.g. .php, *.js" aria-label="File filter">
                <input class="form-control form-control-sm" type="text" name="exclude" value="vendor, node_modules, cache, .git" aria-label="Folders to leave out">
                <div class="d-flex gap-1">
                    <button class="btn btn-sm btn-primary flex-grow-1" type="submit">Search</button>
                    <button class="btn btn-sm btn-outline-secondary" type="button" data-ce-replacepreview title="List the files a replacement would change, without changing them">Preview replace</button>
                </div>
            </form>
            <div class="nim-ce-results small" data-ce-results></div>
        </div>
        <div class="nim-ce-resize" data-ce-resize role="separator" aria-orientation="vertical" tabindex="0" aria-label="Resize the file tree"></div>
    </div>
    <div class="nim-ce-main">
        <div class="nim-ce-tabs" data-ce-tabs role="tablist" aria-label="Open files"></div>
        <div class="nim-ce-crumbs small" data-ce-crumbs></div>
        <div class="nim-ce-banner d-none" data-ce-banner role="alert"></div>
        <div class="nim-ce-panes" data-ce-panes>
            <div class="nim-ce-pane" data-ce-pane-host="0"><div class="nim-ce-editor" data-ce-editor="0"></div><div class="nim-ce-note d-none" data-ce-note="0"></div></div>
            <div class="nim-ce-pane d-none" data-ce-pane-host="1"><div class="nim-ce-editor" data-ce-editor="1"></div><div class="nim-ce-note d-none" data-ce-note="1"></div></div>
        </div>
        <div class="nim-ce-problems d-none" data-ce-problems></div>
        <footer class="nim-ce-status small">
            <span data-ce-pos>Ln 1, Col 1</span>
            <button type="button" class="nim-ce-statbtn" data-ce-lang title="Language of this file">Plain text</button>
            <span data-ce-php class="text-body-secondary" title="The PHP version this website runs; its CLI checks the syntax"></span>
            <span data-ce-enc title="Files are read and saved as UTF-8">UTF-8</span>
            <button type="button" class="nim-ce-statbtn" data-ce-eol title="Line endings (click to change)">LF</button>
            <button type="button" class="nim-ce-statbtn" data-ce-indent title="Indentation (click to change)">Spaces: 4</button>
            <span data-ce-ro class="badge text-bg-secondary d-none">Read-only</span>
            <span class="ms-auto" data-ce-state></span>
            <button type="button" class="nim-ce-statbtn" data-ce-shortcuts title="Keyboard shortcuts"><i class="bi bi-keyboard"></i></button>
            <button type="button" class="nim-ce-statbtn" data-ce-settings title="Editor settings"><i class="bi bi-gear"></i></button>
        </footer>
    </div>
    <div class="nim-ce-overlay d-none" data-ce-overlay>
        <div class="nim-ce-palette" role="dialog" aria-modal="true" aria-label="Quick open">
            <input class="form-control" type="text" data-ce-pinput autocomplete="off" aria-label="Type to search">
            <div class="nim-ce-plist" data-ce-plist role="listbox"></div>
        </div>
    </div>
</div>
<div class="modal fade" id="nim-ce-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content" data-ce-modal></div></div>
</div>
<?php $this->start(); ?><script src="<?= e($this->asset('assets/js/codeeditor.js')) ?>" defer></script><?php $this->end('scripts'); ?>
