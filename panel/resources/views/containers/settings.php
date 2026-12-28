<?php
/**
 * Containers → Settings: General, Defaults, Networking and Storage.
 *
 * @var \NimVor\View\View $this
 * @var string $section
 * @var array<string, string> $restarts
 * @var string $defaultRuntime
 * @var string $restart
 * @var string $start
 * @var string $network
 * @var bool $stopOverStorage
 */
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Container settings<?php $this->end('title'); ?>
<?= $this->partial('containers/_settings_tabs', ['tab' => $section]) ?>

<div class="row g-3">
<?php if ($section === 'general'): ?>
    <?php if ($this->routeAllowed('containers.runtime.default')): ?>
    <div class="col-lg-6"><form method="post" action="<?= e($this->url('containers.runtime.default')) ?>" class="nim-panel p-3 h-100" data-nim-busy><?= $this->csrfField() ?><input type="hidden" name="back" value="settings">
        <label class="form-label fw-semibold" for="default-engine">Default runtime</label>
        <p class="small nim-muted mb-2">Offered first when a single container is created. Applications need Docker with Compose.</p>
        <div class="d-flex gap-2"><select class="form-select form-select-sm w-auto" id="default-engine" name="engine"><?php foreach (['docker' => 'Docker', 'podman' => 'Podman'] as $v => $label): ?><option value="<?= e($v) ?>"<?= $defaultRuntime === $v ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select><button class="btn btn-sm btn-outline-primary">Save</button></div>
    </form></div>
    <?php endif; ?>
    <div class="col-12"><p class="small nim-muted mb-0">What each account may run is set in its hosting plan, under <a href="<?= e($this->url('plans')) ?>">Plans</a>. Remote storage for backups is added under <a href="<?= e($this->url('backups')) ?>">Backups</a>.</p></div>
<?php elseif ($section === 'defaults'): ?>
    <div class="col-lg-6"><form method="post" action="<?= e($this->url('containers.settings.save', ['section' => $section])) ?>" class="nim-panel p-3" data-nim-busy><?= $this->csrfField() ?>
        <p class="small nim-muted">What the form for a single new container starts with. It can be changed each time, and existing containers are not touched.</p>
        <label class="form-label small" for="d-restart">Restart policy</label>
        <select class="form-select form-select-sm mb-2" id="d-restart" name="restart"><?php foreach ($restarts as $v => $label): ?><option value="<?= e($v) ?>"<?= $restart === $v ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
        <label class="form-label small" for="d-start">After creating it</label>
        <select class="form-select form-select-sm mb-2" id="d-start" name="start"><option value="1">Start it</option><option value="0"<?= $start === '0' ? ' selected' : '' ?>>Leave it stopped</option></select>
        <button class="btn btn-sm btn-outline-primary">Save</button>
    </form></div>
<?php elseif ($section === 'networking'): ?>
    <div class="col-lg-6"><form method="post" action="<?= e($this->url('containers.settings.save', ['section' => $section])) ?>" class="nim-panel p-3" data-nim-busy><?= $this->csrfField() ?>
        <label class="form-label small" for="d-network">Default network for a new container</label>
        <input class="form-control form-control-sm mb-1" id="d-network" name="network" value="<?= e($network) ?>" maxlength="63" placeholder="default">
        <div class="form-text mb-2">Empty means the runtime's default. The network must exist when the container is created; see <a href="<?= e($this->url('containers.networks')) ?>">Networks</a>. Applications have their own networks.</div>
        <button class="btn btn-sm btn-outline-primary">Save</button>
    </form></div>
<?php else: ?>
    <div class="col-lg-6"><form method="post" action="<?= e($this->url('containers.enforcement')) ?>" class="nim-panel p-3 h-100" data-nim-busy><?= $this->csrfField() ?>
        <div class="fw-semibold mb-1">When an account is over its storage</div>
        <p class="small nim-muted mb-2">Owners are told at 70, 85, 95 and 100%. Volumes are measured once a day. Nothing is ever deleted.</p>
        <div class="form-check"><input class="form-check-input" type="checkbox" name="stop_over_storage" value="1" id="stop-over"<?= $stopOverStorage ? ' checked' : '' ?>><label class="form-check-label small" for="stop-over">Also stop its applications and keep them stopped (they cannot then be used to delete data: the account removes an application, or you raise the plan)</label></div>
        <button class="btn btn-sm btn-outline-primary mt-2">Save</button>
    </form></div>
<?php endif; ?>
</div>
