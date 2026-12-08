<?php
/** @var \NimVor\View\View $this */
$real = $this->shared('impersonator');
$me = $this->shared('user');
if (!is_array($real) || !is_array($me)) {
    return;
}
?>
<div class="alert alert-warning d-flex flex-wrap align-items-center gap-2 py-2 mb-3" role="status" data-nim-impersonation-bar>
    <i class="bi bi-person-badge" aria-hidden="true"></i>
    <span class="me-auto">You are signed in as <strong><?= e((string) $me['username']) ?></strong> (<?= e((string) ($me['role_label'] ?? '')) ?>), as <?= e((string) $real['username']) ?>. Everything you do is recorded under your name. Passwords, two-factor sign-in and API tokens cannot be changed from here.</span>
    <form method="post" action="<?= e($this->url('impersonate.stop')) ?>" class="m-0">
        <?= $this->csrfField() ?>
        <button class="btn btn-sm btn-dark" type="submit"><i class="bi bi-box-arrow-left me-1" aria-hidden="true"></i>Return to my account</button>
    </form>
</div>
