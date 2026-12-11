<?php
/** @var \NimVor\View\View $this */
/** @var string $licensee */
?>
<?php $this->start(); ?>Licensed example: settings<?php $this->end('title'); ?>
<?php $this->start(); ?>Example plugin<?php $this->end('subtitle'); ?>
<div class="card"><div class="card-body">
    <form method="post" action="/plugins/example-licensed/settings">
        <?= $this->csrfField() ?>
        <label class="form-label" for="licensee">Licensed to</label>
        <input class="form-control mb-3" id="licensee" name="licensee" maxlength="80" value="<?= e($licensee) ?>">
        <button class="btn btn-primary">Save</button>
        <a class="btn btn-outline-secondary" href="/plugins/example-licensed">Back</a>
    </form>
</div></div>
