<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Hosting\Scope;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Repositories\WebsiteRepository;
use NimVor\Services\AuditLogger;
use NimVor\Services\ServerContext;
use NimVor\Services\SettingsService;
use NimVor\Services\SslService;
use NimVor\Support\UserFacingException;
use NimVor\View\View;

/**
 * SSL/TLS for server administrators: SSL hosts, the certificate store,
 * private keys and CSRs made on the server, and the server-wide TLS
 * configuration. Customers use each website's SSL page.
 */
final class SslCenterController extends Controller
{
    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
        private readonly WebsiteRepository $websites,
        private readonly ServerContext $server,
        private readonly SslService $ssl,
        private readonly SettingsService $settings,
        private readonly \NimVor\Services\AutoSslService $autoSsl,
        private readonly \NimVor\Services\JobTracker $jobs,
    ) {
        parent::__construct($view, $session);
    }

    /**
     * Administrators use all of it. A reseller uses the parts that concern websites (hosts, AutoSSL, certificates, keys and CSRs), shown
     * and changed only for their own websites and their customers'; the server-wide TLS settings and the services' certificates stay with
     * administrators.
     */
    private function denied(Request $request, bool $adminOnly = false): ?Response
    {
        $user = $this->user($request);
        if (Scope::isAll($user) || (!$adminOnly && ($user['role_name'] ?? '') === 'reseller')) {
            return null;
        }
        return $this->render('errors/error', ['title' => 'Access denied', 'message' => $adminOnly ? 'This part of SSL/TLS is for server administrators.' : 'The SSL/TLS section is for server administrators and resellers. Each website has its own SSL page.', 'status' => 403], 403);
    }

    private function admin(Request $request): bool
    {
        return Scope::isAll($this->user($request));
    }

    /**
     * Whether every name is one of the websites the user may see (a wildcard name counts when its domain, or a website below it, is).
     *
     * @param list<string> $names
     * @param array<string, mixed> $sites websites by host name (sitesByName)
     */
    private static function covered(array $names, array $sites): bool
    {
        $names = array_values(array_filter(array_map(static fn ($n): string => strtolower(trim((string) $n)), $names)));
        if ($names === []) {
            return false;
        }
        foreach ($names as $n) {
            if (isset($sites[$n])) {
                continue;
            }
            if (str_starts_with($n, '*.')) {
                $base = substr($n, 2);
                $hit = isset($sites[$base]);
                foreach ($sites as $site => $_) {
                    $hit = $hit || str_ends_with((string) $site, '.' . $base);
                }
                if ($hit) {
                    continue;
                }
            }
            return false;
        }
        return true;
    }

    /**
     * Whether a certificate or key belongs to the user's websites: one of its names is theirs and none is another website's on this
     * server (a name nobody here owns, such as a www alias the website never had, does not count against it).
     *
     * @param list<string> $names
     * @param array<string, mixed> $own websites by host name (sitesByName)
     */
    private function owned(Request $request, array $names, array $own): bool
    {
        $mine = false;
        $all = array_flip(array_map('strtolower', $this->websites->domainsOnServer($this->server->id())));
        foreach ($names as $n) {
            $n = strtolower(trim((string) $n));
            if ($n === '') {
                continue;
            }
            if (self::covered([$n], $own)) {
                $mine = true;
            } elseif (isset($all[$n])) {
                return false;
            }
        }
        return $mine;
    }

    /** @return list<int>|null the ids of the websites the user may see; null for an administrator (all) */
    private function siteIds(Request $request): ?array
    {
        if ($this->admin($request)) {
            return null;
        }
        return array_map(static fn (array $w): int => (int) $w['id'], $this->websites->all($this->server->id(), $this->user($request)));
    }

    /** A private key the user may use (a reseller: one whose names are all their websites'). @param array<string, mixed>|null $key */
    private function keyAllowed(Request $request, ?array $key): bool
    {
        return $key !== null && ($this->admin($request) || $this->owned($request, (array) ($key['names'] ?? []), $this->sitesByName($request)));
    }

    /** @param array<string, mixed> $data */
    private function page(string $tab, array $data, ?AgentException $error = null): Response
    {
        return $this->render('ssl/' . $tab, $data + ['tab' => $tab, 'agentError' => $error, 'warnDays' => $this->settings->int('ssl_warning_days')]);
    }

    /** @return array<string, mixed>|null */
    private function call(string $action, array $params, ?AgentException &$error): ?array
    {
        try {
            return json_decode((string) json_encode($this->agent->call($action, $params, 60)), true);
        } catch (AgentException $e) {
            $error = $e;
            return null;
        }
    }

    /** Websites by host name (domain and aliases). @return array<string, array<string, mixed>> */
    private function sitesByName(Request $request): array
    {
        $out = [];
        foreach ($this->websites->all($this->server->id(), $this->user($request)) as $w) {
            foreach (array_merge([(string) $w['domain']], (array) ($w['aliases'] ?? [])) as $n) {
                $out[strtolower((string) $n)] = $w;
            }
        }
        return $out;
    }

    public function hosts(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $error = null;
        $store = $this->call('ssl.store', [], $error);
        $renewal = $error === null ? $this->call('ssl.renewal_status', [], $error) : null;
        $sites = $this->sitesByName($request);
        $hosts = (array) ($store['hosts'] ?? []);
        if (!$this->admin($request)) {
            $hosts = array_values(array_filter($hosts, static fn ($h): bool => isset($sites[strtolower((string) ($h['name'] ?? ''))])));
        }
        return $this->page('hosts', ['hosts' => $hosts, 'sites' => $sites, 'renewal' => $renewal, 'autoSsl' => $this->settings->bool('auto_ssl')], $error);
    }

    /** Turns on certbot's renewal timer (EPEL's package leaves it off). */
    public function enableRenewal(Request $request): Response
    {
        if ($r = $this->denied($request, true)) {
            return $r;
        }
        try {
            $st = (array) $this->agent->call('ssl.renewal_enable', [], 60);
        } catch (UserFacingException $e) {
            $this->audit->record('ssl.renewal_enable', 'server', 'certbot', AuditLogger::FAILURE, ['error' => $e->getMessage()]);
            return $this->redirectWithFailure('/ssl/autossl', $e);
        }
        $this->audit->record('ssl.renewal_enable', 'server', 'certbot', AuditLogger::SUCCESS, ['method' => (string) ($st['method'] ?? '')]);
        return $this->redirectWithSuccess('/ssl/autossl', 'Automatic renewal of Let\'s Encrypt certificates is on (' . (string) ($st['method'] ?? '') . ').');
    }

    public function certificates(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $error = null;
        $store = $this->call('ssl.store', [], $error);
        return $this->page('certificates', ['certificates' => $this->visibleCertificates($request, (array) ($store['certificates'] ?? []))], $error);
    }

    /** @param list<array<string, mixed>> $all @return list<array<string, mixed>> */
    private function visibleCertificates(Request $request, array $all): array
    {
        if ($this->admin($request)) {
            return $all;
        }
        $sites = $this->sitesByName($request);
        return array_values(array_filter($all, function ($c) use ($request, $sites): bool {
            $cert = (array) ($c['certificate'] ?? []);
            $names = (array) ($cert['dns_names'] ?? []);
            return $this->owned($request, $names !== [] ? $names : [(string) ($cert['common_name'] ?? '')], $sites);
        }));
    }

    public function deleteCertificate(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $source = $request->string('source');
        $name = $request->string('name');
        if (!$this->admin($request)) {
            $error = null;
            $store = $this->call('ssl.store', [], $error);
            $mine = array_filter($this->visibleCertificates($request, (array) ($store['certificates'] ?? [])), static fn ($c): bool => ($c['source'] ?? '') === $source && ($c['name'] ?? '') === $name);
            if ($error !== null || $mine === []) {
                return $this->redirectWithError('/ssl/certificates', 'That certificate is not one of your websites\'.');
            }
        }
        try {
            match ($source) {
                'letsencrypt' => $this->agent->call('ssl.delete', ['cert_name' => $name], 60),
                'nimvor' => $this->agent->call('ssl.custom_delete', ['name' => $name], 60),
                default => throw new UserFacingException('Only Let\'s Encrypt and NimVor certificates can be deleted here.'),
            };
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/ssl/certificates', $e);
        }
        $this->audit->record('ssl.certificate_delete', 'server', 'ssl', AuditLogger::SUCCESS, ['source' => $source, 'name' => $name]);
        return $this->redirectWithSuccess('/ssl/certificates', 'Certificate ' . $name . ' deleted.');
    }

    public function keys(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $error = null;
        $list = $this->call('ssl.keys', [], $error);
        $id = (string) $request->query('id', '');
        $key = $id !== '' && $error === null ? $this->call('ssl.key', ['id' => $id], $error) : null;
        if (!$this->keyAllowed($request, $key)) {
            $key = null;
        }
        $keys = (array) ($list['keys'] ?? []);
        if (!$this->admin($request)) {
            $byName = $this->sitesByName($request);
            $keys = array_values(array_filter($keys, fn ($k): bool => $this->owned($request, (array) ($k['names'] ?? []), $byName)));
        }
        $sites = $this->websites->all($this->server->id(), $this->user($request));
        return $this->page('keys', ['keys' => $keys, 'keyTypes' => (array) ($list['key_types'] ?? []), 'key' => $key, 'websites' => $sites], $error);
    }

    public function createCsr(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $names = array_values(array_filter(array_map(static fn (string $n): string => strtolower(trim($n)), preg_split('/[\s,]+/', $request->string('names')) ?: [])));
        if (!$this->admin($request) && !$this->owned($request, $names, $this->sitesByName($request))) {
            return $this->redirectWithError('/ssl/keys', 'A key and CSR can be made only for host names of your own websites.');
        }
        $params = [
            'names' => $names, 'organization' => $request->string('organization'), 'organizational_unit' => $request->string('organizational_unit'),
            'locality' => $request->string('locality'), 'province' => $request->string('province'), 'country' => strtoupper($request->string('country')),
            'email' => $request->string('email'), 'key_type' => $request->string('key_type'),
            'self_signed_days' => $request->input('self_signed') === '1' ? max(1, min(825, (int) $request->input('self_signed_days', 365))) : 0,
        ];
        try {
            $res = (array) $this->agent->call('ssl.csr_create', $params, 120);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/ssl/keys', $e);
        }
        $this->audit->record('ssl.csr_create', 'server', 'ssl', AuditLogger::SUCCESS, ['id' => $res['id'] ?? '', 'names' => $names, 'key_type' => $params['key_type'], 'self_signed' => $params['self_signed_days'] > 0]);
        return $this->redirectWithSuccess('/ssl/keys?id=' . rawurlencode((string) ($res['id'] ?? '')), 'Key and CSR created. Send the CSR to your certificate authority; the private key stays on this server.');
    }

    public function installKey(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $id = $request->string('key_id');
        $back = '/ssl/keys?id=' . rawurlencode($id);
        $site = $this->websites->find($this->server->id(), (int) $request->input('website_id', 0), $this->user($request));
        if ($site === null) {
            return $this->redirectWithError($back, 'Choose a website.');
        }
        if (!$this->admin($request)) {
            $error = null;
            if (!$this->keyAllowed($request, $this->call('ssl.key', ['id' => $id], $error)) || $error !== null) {
                return $this->redirectWithError($back, 'That key is not one of your websites\'.');
            }
        }
        try {
            $this->ssl->installFromKey($site, $id, (string) $request->input('certificate', ''), (string) $request->input('chain', ''), $request->input('self_signed') === '1');
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($back, $e);
        }
        return $this->redirectWithSuccess('/sites/' . (int) $site['id'] . '/ssl', 'Certificate installed on ' . $site['domain'] . ' and HTTPS enabled.');
    }

    public function deleteKey(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $id = $request->string('id');
        if (!$this->admin($request)) {
            $error = null;
            if (!$this->keyAllowed($request, $this->call('ssl.key', ['id' => $id], $error)) || $error !== null) {
                return $this->redirectWithError('/ssl/keys', 'That key is not one of your websites\'.');
            }
        }
        try {
            $this->agent->call('ssl.key_delete', ['id' => $id], 60);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/ssl/keys', $e);
        }
        $this->audit->record('ssl.key_delete', 'server', 'ssl', AuditLogger::SUCCESS, ['id' => $id]);
        return $this->redirectWithSuccess('/ssl/keys', 'Key ' . $id . ' deleted.');
    }

    public function csrDownload(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $error = null;
        $key = $this->call('ssl.key', ['id' => (string) $request->query('id', '')], $error);
        if ($key === null || empty($key['csr']) || !$this->keyAllowed($request, $key)) {
            return $this->redirectWithError('/ssl/keys', 'That CSR does not exist.');
        }
        $file = preg_replace('/[^a-z0-9.-]/', '_', (string) $key['id']) . '.csr';
        return new Response((string) $key['csr'], 200, ['Content-Type' => 'application/pkcs10', 'Content-Disposition' => 'attachment; filename="' . $file . '"', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function tls(Request $request): Response
    {
        if ($r = $this->denied($request, true)) {
            return $r;
        }
        $error = null;
        $tls = $this->call('ssl.tls_get', [], $error);
        return $this->page('tls', ['tls' => $tls], $error);
    }

    public function saveTls(Request $request): Response
    {
        if ($r = $this->denied($request, true)) {
            return $r;
        }
        $profile = ['protocols' => $request->string('protocols'), 'ciphers' => $request->string('ciphers'), 'session_tickets' => $request->input('session_tickets') === '1'];
        try {
            $res = (array) $this->agent->call('ssl.tls_set', $profile, 120);
        } catch (UserFacingException $e) {
            $this->audit->record('ssl.tls', 'server', 'nginx', AuditLogger::FAILURE, $profile + ['error' => $e->getMessage()]);
            return $this->redirectWithFailure('/ssl/tls', $e);
        }
        $this->audit->record('ssl.tls', 'server', 'nginx', AuditLogger::SUCCESS, $profile);
        $moved = (int) ($res['migrated_vhosts'] ?? 0);
        return $this->redirectWithSuccess('/ssl/tls', 'TLS configuration applied and Nginx reloaded.' . ($moved > 0 ? ' ' . $moved . ' website configuration(s) now use it.' : ''));
    }

    /** Certificates and TLS of the panel, the mail server and the host name. */
    public function services(Request $request): Response
    {
        if ($r = $this->denied($request, true)) {
            return $r;
        }
        $error = null;
        $svc = $this->call('ssl.services', [], $error);
        $account = null;
        $activeProvider = $this->settings->string('acme_provider') ?: 'letsencrypt';
        // ?provider= lets the admin preview another CA's account before
        // switching to it; the active one is the stored setting.
        $shown = (string) $request->query('provider', $activeProvider);
        if ($error === null) {
            try {
                $account = (array) $this->agent->call('ssl.account', ['provider' => $shown]);
            } catch (AgentException) {
                $account = null;
            }
        }
        return $this->page('services', ['svc' => $svc, 'account' => $account, 'activeProvider' => $activeProvider, 'defaultEmail' => (string) ($this->user($request)['email'] ?? '')], $error);
    }

    /**
     * Register the ACME account for a provider (Let's Encrypt, ZeroSSL or
     * Buypass), or update its contact email, after the administrator accepts
     * the Terms of Service. Issuing certificates registers implicitly too,
     * but a bad contact (e.g. an example.com address) or a missing ZeroSSL
     * EAB then fails every certificate; registering here surfaces the
     * problem once, up front, and makes the provider the active one.
     */
    public function accountRegister(Request $request): Response
    {
        if ($r = $this->denied($request, true)) {
            return $r;
        }
        $provider = (string) $request->input('provider', 'letsencrypt');
        $params = [
            'provider' => $provider,
            'email' => strtolower(trim($request->string('email'))),
            'agree_tos' => $request->input('agree_tos') === '1',
            'staging' => $request->input('staging') === '1',
            'eab_kid' => trim($request->string('eab_kid')),
            'eab_hmac_key' => trim($request->string('eab_hmac_key')),
        ];
        try {
            $res = (array) $this->agent->call('ssl.account_register', $params, 120);
        } catch (UserFacingException $e) {
            // The EAB HMAC key is a secret; never record it.
            $this->audit->record('ssl.account_register', 'server', $provider, AuditLogger::FAILURE, ['provider' => $provider, 'email' => $params['email'], 'error' => $e->getMessage()]);
            return $this->redirectWithFailure('/ssl/services?provider=' . urlencode($provider) . '#lets-encrypt-account', $e);
        }
        // The registered provider becomes the active certificate authority.
        $this->settings->update(['acme_provider' => $provider], $this->userId($request));
        $this->audit->record('ssl.account_register', 'server', $provider, AuditLogger::SUCCESS, ['provider' => $provider, 'email' => $params['email'], 'updated' => (bool) ($res['updated'] ?? false)]);
        $label = ['letsencrypt' => "Let's Encrypt", 'zerossl' => 'ZeroSSL', 'buypass' => 'Buypass Go'][$provider] ?? $provider;
        return $this->redirectWithSuccess('/ssl/services#lets-encrypt-account', ($res['updated'] ?? false)
            ? 'The ' . $label . ' account contact was updated to ' . $params['email'] . '. It is the active certificate authority.'
            : 'A ' . $label . ' account was registered with ' . $params['email'] . '. It is now the active certificate authority; certificates can be issued.');
    }

    public function serviceCert(Request $request): Response
    {
        if ($r = $this->denied($request, true)) {
            return $r;
        }
        $service = $request->string('service');
        $name = $request->string('cert_name');
        try {
            $this->agent->call('ssl.service_cert', ['service' => $service, 'cert_name' => $name], 120);
        } catch (UserFacingException $e) {
            $this->audit->record('ssl.service_cert', 'server', $service, AuditLogger::FAILURE, ['cert_name' => $name, 'error' => $e->getMessage()]);
            return $this->redirectWithFailure('/ssl/services', $e);
        }
        $this->audit->record('ssl.service_cert', 'server', $service, AuditLogger::SUCCESS, ['cert_name' => $name]);
        $label = $service === 'panel' ? 'The panel' : 'The mail server';
        return $this->redirectWithSuccess('/ssl/services', $name === '' ? $label . ' uses its previous certificate again.' : $label . ' now uses the certificate ' . $name . '.' . ($service === 'panel' ? ' Reload the page if the browser still shows the old one.' : ''));
    }

    public function mailTls(Request $request): Response
    {
        if ($r = $this->denied($request, true)) {
            return $r;
        }
        $profile = ['protocols' => $request->string('protocols'), 'ciphers' => $request->string('ciphers')];
        try {
            $this->agent->call('ssl.mail_tls', $profile, 120);
        } catch (UserFacingException $e) {
            $this->audit->record('ssl.mail_tls', 'server', 'mail', AuditLogger::FAILURE, $profile + ['error' => $e->getMessage()]);
            return $this->redirectWithFailure('/ssl/services', $e);
        }
        $this->audit->record('ssl.mail_tls', 'server', 'mail', AuditLogger::SUCCESS, $profile);
        return $this->redirectWithSuccess('/ssl/services', 'The mail server\'s TLS configuration was applied; Postfix and Dovecot were reloaded.');
    }

    public function hostnameIssue(Request $request): Response
    {
        if ($r = $this->denied($request, true)) {
            return $r;
        }
        // Expiry notices go to the administrator who asked.
        $email = (string) ($this->user($request)['email'] ?? '');
        $email = filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '';
        $provider = $this->settings->string('acme_provider') ?: 'letsencrypt';
        try {
            $res = (array) $this->agent->call('ssl.hostname_issue', ['email' => $email, 'provider' => $provider], 60);
        } catch (UserFacingException $e) {
            $this->audit->record('ssl.hostname_issue', 'server', 'hostname', AuditLogger::FAILURE, ['error' => $e->getMessage()]);
            return $this->redirectWithFailure('/ssl/services', $e);
        }
        $this->jobs->track((string) $res['job_id'], 'Let\'s Encrypt for ' . (string) ($res['hostname'] ?? 'the host name'), 'server', (string) $this->server->id(), $this->userId($request));
        $this->audit->record('ssl.hostname_issue', 'server', 'hostname', AuditLogger::SUCCESS, ['hostname' => $res['hostname'] ?? '']);
        $this->flashJob((string) $res['job_id']);
        return $this->redirectWithSuccess('/ssl/services', 'Asking Let\'s Encrypt for a certificate for ' . (string) ($res['hostname'] ?? 'the host name') . '; the window shows its progress. When it is issued, choose it for the panel and the mail server below.');
    }

    /** AutoSSL: provider, settings, next check, queue, log, certbot's renewals. */
    public function autossl(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $error = null;
        $renewal = $this->call('ssl.renewal_status', [], $error);
        $renewLog = $error === null ? $this->call('ssl.renewal_log', [], $error) : null;
        $last = $this->autoSsl->lastSchedulerRun();
        $only = $this->siteIds($request);
        $queued = $this->autoSsl->queued($only);
        return $this->page('autossl', [
            'renewal' => $this->admin($request) ? $renewal : null,
            'renewLog' => $this->admin($request) ? (array) ($renewLog['lines'] ?? []) : [],
            'admin' => $this->admin($request),
            'log' => $this->autoSsl->recentLog(300, $only),
            'queued' => $queued,
            'nextCheck' => $last !== null ? $last + 300 : null,
            'autoNew' => $this->settings->bool('auto_ssl'),
            'autoReplace' => $this->settings->bool('auto_ssl_replace'),
        ], $error);
    }

    /** Run AutoSSL for all websites now: queue them, then work through the first few. */
    public function autosslRun(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        try {
            $n = $this->autoSsl->queue(true, $this->siteIds($request));
        } catch (AgentException $e) {
            return $this->redirectWithFailure('/ssl/autossl', $e);
        }
        $this->audit->record('ssl.autossl_run', 'server', 'autossl', AuditLogger::SUCCESS, ['queued' => $n]);
        if ($n === 0) {
            return $this->redirectWithSuccess('/ssl/autossl', 'Every website already has a valid certificate; nothing to do.');
        }
        // The first ones now (each can take up to a minute), the rest with
        // the scheduler every 5 minutes.
        // A web request gets longer than PHP's default; the command line (and the test suite, whose clock this would
        // otherwise restart at 300 s for every later test) has no limit to raise.
        if (PHP_SAPI !== 'cli') {
            @set_time_limit(300);
        }
        $done = $this->autoSsl->process(3, $this->siteIds($request));
        return $this->redirectWithSuccess('/ssl/autossl', $n . ' website(s) queued; ' . count($done) . ' handled now, the rest within the next scheduler runs (every 5 minutes). See the log below.');
    }
}
