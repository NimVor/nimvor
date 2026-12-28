<?php
/** @var \NimVor\View\View $this */
/** @var list<array<string, mixed>> $plans */
/** @var array<string, mixed>|null $edit */
use NimVor\Services\PlanService;

$errorsAll = (array) ($errors ?? []);
// Which window a refused save reopens: the plan's, or New plan.
$failedId = $old !== [] ? (int) ($old['plan_id'] ?? 0) : -1;
// /plans?edit=ID (older links) opens that plan's window.
$openId = $failedId >= 0 ? $failedId : (is_array($edit ?? null) ? (int) $edit['id'] : -1);
$lim = static fn ($v): string => (int) $v === 0 ? '∞' : (string) (int) $v;
$admin = \NimVor\Hosting\Scope::isAll((array) ($user ?? []));
?>
<?php $this->start(); ?>Hosting plans<?php $this->end('title'); ?>
<?php $this->start(); ?>Limits for hosting customers<?= $admin ? ' and resellers' : '' ?><?php $this->end('subtitle'); ?>
<?php $this->start(); ?><button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#plan-new"><i class="bi bi-plus-lg me-1"></i>New plan</button><?php $this->end('actions'); ?>
<div class="card">
            <?php if ($plans === []): ?>
                <div class="card-body text-body-secondary">No plans yet. Users without a plan are unlimited.</div>
            <?php else: ?>
                <div class="table-responsive"><table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Plan</th><th class="text-center">Websites</th><th class="text-center">Databases</th><th class="text-center">Cron</th><th class="text-center">Workers</th><?php if ($admin): ?><th class="text-center">Customers</th><?php endif; ?><th class="text-center">Disk</th><th class="text-center">Bandwidth</th><th class="text-center">Email</th><th class="text-center">FTP</th><th class="text-center">CPU / memory</th><th class="text-center">Users</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($plans as $p): ?>
                        <tr>
                            <td><strong><?= e($p['name']) ?></strong><?php if ($p['owner_name'] !== null && $admin): ?> <span class="badge text-bg-light border">reseller <?= e($p['owner_name']) ?></span><?php endif; ?><div class="small text-body-secondary"><?= e($p['description']) ?></div></td>
                            <td class="text-center"><?= e($lim($p['max_websites'])) ?></td>
                            <td class="text-center"><?= e($lim($p['max_databases'])) ?></td>
                            <td class="text-center"><?= e($lim($p['max_cron_jobs'])) ?></td>
                            <td class="text-center"><?= e($lim($p['max_workers'])) ?></td>
                            <?php if ($admin): ?><td class="text-center"><?= e($lim($p['max_customers'])) ?></td><?php endif; ?>
                            <td class="text-center text-nowrap"><?= (int) $p['disk_quota_mb'] === 0 ? '∞' : e(format_bytes((int) $p['disk_quota_mb'] * 1048576)) ?></td>
                            <td class="text-center text-nowrap"><?= (int) $p['bandwidth_mb'] === 0 ? '∞' : e(format_bytes((int) $p['bandwidth_mb'] * 1048576)) ?></td>
                            <td class="text-center"><?= e($lim($p['max_email_accounts'])) ?></td>
                            <td class="text-center"><?= e($lim($p['max_ftp_accounts'])) ?></td>
                            <td class="text-center text-nowrap small"><?= (int) ($p['cpu_percent'] ?? 0) > 0 ? (int) $p['cpu_percent'] . '%' : '∞' ?> / <?= (int) ($p['memory_mb'] ?? 0) > 0 ? e(format_bytes((int) $p['memory_mb'] * 1048576, 0)) : '∞' ?></td>
                            <td class="text-center"><?= (int) $p['users'] ?></td>
                            <td class="text-end text-nowrap">
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#plan-edit-<?= (int) $p['id'] ?>" title="Edit" aria-label="Edit <?= e($p['name']) ?>"><i class="bi bi-pencil"></i></button>
                                <form class="d-inline" method="post" action="<?= e($this->url('plans.delete', ['id' => (int) $p['id']])) ?>" data-nim-confirm="Delete the plan <?= e($p['name']) ?>?"><?= $this->csrfField() ?><button class="btn btn-sm btn-outline-danger" title="Delete"><i class="bi bi-trash"></i></button></form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            <?php endif; ?>
    <div class="card-footer small text-body-secondary">0 means unlimited. A reseller's plan also caps the total used by the reseller and all of their customers. Disk use is measured hourly.</div>
</div>

<?php
$containerPlans ??= [];
$containerApps ??= [];
$containerPolicies ??= [];
$withContainers = $containerApps !== [];
$planForm = function (array $form, int $pid, string $px, array $ferr) use ($admin, $featureLists, $withContainers, $containerPlans, $containerApps, $containerPolicies): void {
    // A refused save brings back what was typed; otherwise what the plan allocates now.
    $c = array_key_exists('container_section', $form) ? $form : (array) ($containerPlans[$pid] ?? []);
    $enabled = array_key_exists('container_section', $form) ? !empty($form['container_enabled']) : (int) ($c['max_containers'] ?? 0) > 0;
    $chosen = (array) ($c['apps'] ?? []);
    ?>
<form method="post" action="<?= e($this->url('plans.store')) ?>" data-nim-busy>
    <?= $this->csrfField() ?>
    <?php if ($pid > 0): ?><input type="hidden" name="plan_id" value="<?= $pid ?>"><?php endif; ?>
    <?php if ($withContainers): ?>
    <div class="nim-subtabs" role="tablist">
        <button type="button" role="tab" class="active" data-bs-toggle="tab" data-bs-target="#<?= e($px) ?>t-general" aria-selected="true">Hosting</button>
        <button type="button" role="tab" data-bs-toggle="tab" data-bs-target="#<?= e($px) ?>t-containers" aria-selected="false">Container hosting</button>
    </div>
    <div class="tab-content"><div class="tab-pane fade show active" id="<?= e($px) ?>t-general" role="tabpanel">
    <?php endif; ?>
    <?= $this->partial('partials/field', ['idPrefix' => $px, 'errors' => $ferr, 'name' => 'name', 'label' => 'Name', 'value' => (string) ($form['name'] ?? ''), 'attrs' => ['required' => 'required', 'maxlength' => '60']]) ?>
    <?= $this->partial('partials/field', ['idPrefix' => $px, 'errors' => $ferr, 'name' => 'description', 'label' => 'Description (optional)', 'value' => (string) ($form['description'] ?? ''), 'attrs' => ['maxlength' => '300']]) ?>
    <div class="row g-2">
        <?php foreach (PlanService::FIELDS as $f => $label): if ($f === 'max_customers' && !$admin) { continue; } ?>
            <div class="col-6"><?= $this->partial('partials/field', ['idPrefix' => $px, 'errors' => $ferr, 'name' => $f, 'label' => $label, 'type' => 'number', 'value' => (string) ($form[$f] ?? '0'), 'attrs' => ['min' => '0']]) ?></div>
        <?php endforeach; ?>
    </div>
    <fieldset class="border rounded p-2 mb-3"><legend class="float-none w-auto px-1 mb-0 small fw-semibold">Resource limits (CPU, memory)</legend>
        <div class="row g-2">
            <?php foreach (PlanService::LIMITS as $f => [$label, $min, $max, $unit]): ?>
                <div class="col-6"><?= $this->partial('partials/field', ['idPrefix' => $px, 'errors' => $ferr, 'name' => $f, 'label' => $label . ($unit !== '' ? ' (' . $unit . ')' : ''), 'type' => 'number', 'value' => (string) ($form[$f] ?? '0'), 'attrs' => ['min' => '0', 'max' => (string) $max]]) ?></div>
            <?php endforeach; ?>
        </div>
        <div class="form-text mt-0">0 = no limit. Applied with cgroups to all of an account's websites (PHP), cron jobs and workers together, and to its SSH/SFTP logins; changes apply at once.<?= $admin ? '' : ' Your own plan\'s limits cap these.' ?></div>
    </fieldset>
    <div class="form-check mb-3"><input type="hidden" name="ffmpeg" value="0"><input class="form-check-input" type="checkbox" id="<?= e($px) ?>ffmpeg" name="ffmpeg" value="1"<?= !empty($form['ffmpeg']) ? ' checked' : '' ?>><label class="form-check-label" for="<?= e($px) ?>ffmpeg">FFmpeg (audio and video processing)</label><div class="form-text mt-0">The plan's accounts may run the server's FFmpeg<?= $admin ? '' : ' (when your own plan includes it)' ?>.</div></div>
    <?php if ($admin || ($featureLists ?? []) !== []): $fl = (string) ($form['feature_list_id'] ?? ''); ?>
        <label class="form-label" for="<?= e($px) ?>features">Feature list</label>
        <select class="form-select form-select-sm mb-1" id="<?= e($px) ?>features" name="feature_list_id">
            <option value="">All features</option>
            <?php foreach ($featureLists ?? [] as $l): ?><option value="<?= (int) $l['id'] ?>"<?= $fl === (string) $l['id'] ? ' selected' : '' ?>><?= e($l['name']) ?></option><?php endforeach; ?>
        </select>
        <div class="form-text mt-0 mb-3">Which panel features the plan's accounts can use<?= $admin ? '' : ', within what your own plan includes' ?>.<?php if ($admin): ?> <a href="<?= e($this->url('features')) ?>">Manage feature lists</a><?php endif; ?></div>
    <?php endif; ?>
    <?php if ($withContainers): ?>
    </div><div class="tab-pane fade" id="<?= e($px) ?>t-containers" role="tabpanel">
        <input type="hidden" name="container_section" value="1">
        <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="<?= e($px) ?>c-on" name="container_enabled" value="1"<?= $enabled ? ' checked' : '' ?>><label class="form-check-label" for="<?= e($px) ?>c-on">Enable container hosting</label><div class="form-text mt-0">Applications run with Docker. The plan's feature list must include Containers.</div></div>
        <?php if (isset($ferr['container_memory_mb'])): ?><div class="alert alert-danger small py-1" role="alert"><?= e((string) $ferr['container_memory_mb']) ?></div><?php endif; ?>
        <div class="row g-2 mb-2">
            <?php foreach (['max_containers' => 'Containers', 'max_running_containers' => 'Running at once', 'container_cpu_percent' => 'CPU (%)', 'container_memory_mb' => 'Memory (MB)', 'container_storage_mb' => 'Storage (MB)', 'max_container_domains' => 'Domains', 'container_backup_mb' => 'Backup space (MB)'] as $k => $label): ?>
                <div class="col-6 col-md-4"><label class="form-label small" for="<?= e($px . $k) ?>"><?= e($label) ?></label><input class="form-control form-control-sm" type="number" min="0" id="<?= e($px . $k) ?>" name="<?= e($k) ?>" value="<?= (int) ($c[$k] ?? 0) ?>"></div>
            <?php endforeach; ?>
        </div>
        <div class="form-text mt-0 mb-2">0 running, CPU, storage or domains adds no further limit. 0 backup space means no backups.</div>
        <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="<?= e($px) ?>c-upd" name="container_updates" value="1"<?= (int) ($c['container_updates'] ?? 0) === 1 ? ' checked' : '' ?>><label class="form-check-label small" for="<?= e($px) ?>c-upd">Accounts may update their applications to approved versions</label></div>
        <fieldset class="mb-3"><legend class="small fw-semibold mb-1">Allowed applications (none ticked = every offered one)</legend><div class="d-flex flex-wrap gap-3">
            <?php foreach ($containerApps as $t): $slug = (string) $t['slug']; $offered = (int) ($containerPolicies[$slug]['customer_enabled'] ?? 0) === 1; ?>
                <div class="form-check"><input class="form-check-input" type="checkbox" name="apps[]" value="<?= e($slug) ?>" id="<?= e($px . 'a-' . $slug) ?>"<?= in_array($slug, $chosen, true) ? ' checked' : '' ?>><label class="form-check-label small<?= $offered ? '' : ' nim-muted' ?>" for="<?= e($px . 'a-' . $slug) ?>"><?= e((string) $t['title']) ?><?= $offered ? '' : ' (not offered)' ?></label></div>
            <?php endforeach; ?>
        </div></fieldset>
    </div></div>
    <?php endif; ?>
    <div class="d-flex justify-content-end gap-2">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-sm btn-primary"><span class="spinner-border spinner-border-sm d-none me-1" aria-hidden="true"></span><?= $pid > 0 ? 'Save plan' : 'Create plan' ?></button>
    </div>
</form>
<?php };
echo $this->modalStart('plan-new', 'New plan', $openId === 0);
$planForm($failedId === 0 ? $old : [], 0, 'pn-', $failedId === 0 ? $errorsAll : []);
echo $this->modalEnd();
foreach ($plans as $p) {
    $pid = (int) $p['id'];
    echo $this->modalStart('plan-edit-' . $pid, 'Edit plan ' . $p['name'], $openId === $pid);
    $planForm($failedId === $pid ? $old : $p, $pid, 'pe' . $pid . '-', $failedId === $pid ? $errorsAll : []);
    echo $this->modalEnd();
}
?>
