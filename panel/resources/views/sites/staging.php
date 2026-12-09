<?php
/**
 * Website → Staging.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $site
 * @var ?array<string, mixed> $live      the live website, when this one is a staging copy
 * @var ?array<string, mixed> $copy      the staging copy of this website, if it has one
 * @var string $blocker
 */
$id = (int) $site['id'];
?>
<?= $this->partial('sites/header', ['site' => $site, 'tab' => 'staging']) ?>

<div class="alert alert-info small"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>A staging copy is a copy of the website's <strong>files</strong> on <code>staging.<?= e($live !== null ? (string) $live['domain'] : (string) $site['domain']) ?></code>, to try changes without touching the live website. Databases are not copied, so it is offered only for websites without databases of their own and whose files hold no database settings. WordPress has its own staging tool on the WordPress page.</div>

<?php if ($live !== null): ?>
    <div class="card">
        <div class="card-header"><i class="bi bi-box-arrow-up me-1" aria-hidden="true"></i>This is the staging copy of <a href="<?= e($this->url('sites.staging', ['id' => (int) $live['id']])) ?>"><?= e((string) $live['domain']) ?></a></div>
        <form class="card-body" method="post" action="<?= e($this->url('sites.staging.push', ['id' => $id])) ?>" data-nim-busy>
            <?= $this->csrfField() ?>
            <p class="small">Copies this copy's files over <strong><?= e((string) $live['domain']) ?></strong>. Files with the same name are replaced; files that exist only on the live website stay. A restore point of the live files is saved first.</p>
            <label class="form-label" for="st-confirm">Type <strong><?= e((string) $live['domain']) ?></strong> to confirm</label>
            <input class="form-control mb-2" id="st-confirm" name="confirm" autocomplete="off" required>
            <button class="btn btn-warning" type="submit"><i class="bi bi-cloud-upload me-1" aria-hidden="true"></i>Push to the live website</button>
        </form>
    </div>
<?php elseif ($copy !== null): ?>
    <div class="card">
        <div class="card-header"><i class="bi bi-files me-1" aria-hidden="true"></i>Staging copy</div>
        <div class="card-body">
            <p>The staging copy is <a href="<?= e($this->url('sites.staging', ['id' => (int) $copy['id']])) ?>"><?= e((string) $copy['domain']) ?></a>. Make changes there, look at them, then push them to this website from its Staging page.</p>
            <form method="post" action="<?= e($this->url('sites.staging.refresh', ['id' => $id])) ?>" data-nim-busy data-nim-confirm="Copy this website's files over the staging copy? A restore point of the copy is saved first.">
                <?= $this->csrfField() ?>
                <button class="btn btn-outline-secondary" type="submit"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Refresh staging from the live website</button>
            </form>
        </div>
    </div>
<?php elseif ($blocker !== ''): ?>
    <div class="alert alert-warning small mb-0"><?= e($blocker) ?></div>
<?php else: ?>
    <div class="card">
        <div class="card-header"><i class="bi bi-files me-1" aria-hidden="true"></i>Make a staging copy</div>
        <form class="card-body" method="post" action="<?= e($this->url('sites.staging.create', ['id' => $id])) ?>" data-nim-busy>
            <?= $this->csrfField() ?>
            <p class="small">Creates the subdomain <code>staging.<?= e((string) $site['domain']) ?></code> under this website's account and copies the files into it. If the files hold database settings the copy is refused and nothing is created.</p>
            <button class="btn btn-primary" type="submit"><i class="bi bi-files me-1" aria-hidden="true"></i>Make staging copy</button>
        </form>
    </div>
<?php endif; ?>
