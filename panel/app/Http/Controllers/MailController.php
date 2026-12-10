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
use NimVor\Services\JobTracker;
use NimVor\Services\MailService;
use NimVor\Services\ServerContext;
use NimVor\Services\SiteOverview;
use NimVor\Support\UserFacingException;
use NimVor\Support\ValidationException;
use NimVor\View\View;

final class MailController extends Controller
{
    public const PACKAGES = ['postfix', 'dovecot-imapd', 'dovecot-lmtpd', 'dovecot-sieve', 'opendkim'];

    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly MailService $mail,
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
        private readonly JobTracker $jobs,
        private readonly WebsiteRepository $sites,
        private readonly ServerContext $server,
        private readonly SiteOverview $overview,
        private readonly \NimVor\Services\MailNamesAuto $namesAuto,
        private readonly \NimVor\Services\MailReputationService $reputation,
        private readonly \NimVor\Services\InstallQueueService $queue,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        return $this->render('mail/index', [
            'status' => $this->mail->status(), 'domains' => $this->mail->domains($user),
            'websites' => $this->sites->all($this->server->id(), $user), 'admin' => Scope::isAll($user),
            'preselect' => (int) $request->query('website', 0),
        ]);
    }

    /** Can this server's mail be delivered: reverse name, forward name and blocklists of its address (administrators). */
    public function reputation(Request $request): Response
    {
        if (!Scope::isAll($this->user($request))) {
            return $this->redirectWithError('/mail', 'The sending reputation of the server is for server administrators.');
        }
        $status = $this->mail->status();
        $ip = $this->overview->serverIp();
        $host = (string) ($status['hostname'] ?? '');
        return $this->render('mail/reputation', [
            'status' => $status, 'ip' => $ip, 'host' => $host,
            'result' => $ip !== null && $host !== '' ? $this->reputation->check($ip, $host) : null,
        ]);
    }

    /** @param callable(): string $fn */
    private function act(Request $request, string $to, callable $fn): Response
    {
        try {
            return $this->redirectWithSuccess($to, $fn());
        } catch (ValidationException $e) {
            return $this->backWithErrors($to, $e, $request->all());
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
    }

    public function install(Request $request): Response
    {
        $added = $this->queue->add('Install the mail server', 'packages.install', ['names' => self::PACKAGES], $this->userId($request));
        $this->audit->record('packages.install', 'server', 'mail', AuditLogger::SUCCESS, ['names' => self::PACKAGES, 'queued' => true]);
        return $this->redirectWithSuccess('/mail', ($added['duplicate'] ? 'Installing the mail server is already in the installation queue.' : 'Installing Postfix, Dovecot and OpenDKIM was added to the installation queue.') . ' When it is done, set up email below.');
    }

    public function setup(Request $request): Response
    {
        return $this->act($request, '/mail', function () use ($request): string {
            $host = strtolower(trim($request->string('hostname'), " ."));
            if (!preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host)) {
                throw new ValidationException(['hostname' => 'Enter the mail server\'s full host name, e.g. mail.example.com.']);
            }
            $res = (array) $this->agent->call('mail.configure', ['hostname' => $host, 'confirm_edit_package_config' => $request->input('confirm') === '1'], 180);
            $this->audit->record('mail.configure', 'server', 'mail', AuditLogger::SUCCESS, ['hostname' => $host]);
            return 'Email is set up. ' . implode(' ', array_map('strval', (array) ($res['notes'] ?? [])));
        });
    }

    public function installSpam(Request $request): Response
    {
        $added = $this->queue->add('Install the spam filter', 'packages.install', ['name' => 'rspamd'], $this->userId($request));
        $this->audit->record('packages.install', 'server', 'mail', AuditLogger::SUCCESS, ['name' => 'rspamd', 'queued' => true]);
        return $this->redirectWithSuccess('/mail', ($added['duplicate'] ? 'Installing Rspamd is already in the installation queue.' : 'Installing Rspamd was added to the installation queue.') . ' When it is done, turn the spam filter on below.');
    }

    public function spam(Request $request): Response
    {
        return $this->act($request, '/mail', function () use ($request): string {
            $mark = (float) $request->input('add_header', 6);
            $reject = (float) $request->input('reject', 15);
            if ($mark < 1 || $mark > 50 || $reject <= $mark || $reject > 100) {
                throw new ValidationException(['add_header' => 'Use a marking score of 1–50 and a higher rejection score (at most 100).']);
            }
            $params = ['enabled' => $request->input('enabled') === '1', 'add_header' => $mark, 'reject' => $reject, 'own_domain_spoof' => $request->input('own_domain_spoof') === '1', 'confirm_replace' => $request->input('confirm_replace') === '1'];
            $this->agent->call('mail.spam_configure', $params + $this->mail->spamExceptions(), 120);
            $this->audit->record('mail.spam_configure', 'server', 'mail', AuditLogger::SUCCESS, $params);
            return $params['enabled'] ? 'The spam filter is on.' : 'The spam filter is off.';
        });
    }

    public function installWebmail(Request $request): Response
    {
        try {
            $res = (array) $this->agent->call('mail.webmail_install', []);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/mail', $e);
        }
        $this->jobs->track((string) $res['job_id'], 'Install webmail', 'server', 'mail', $this->userId($request));
        $this->audit->record('mail.webmail_install', 'server', 'mail', AuditLogger::SUCCESS, []);
        $this->flashJob((string) $res['job_id']);
        return $this->redirectWithSuccess('/mail', 'Installing Roundcube. Then turn webmail on below.');
    }

    public function webmail(Request $request): Response
    {
        return $this->act($request, '/mail', function () use ($request): string {
            $enabled = $request->input('enabled') === '1';
            $params = ['enabled' => $enabled];
            if ($enabled) {
                $host = strtolower(rtrim(trim((string) $request->input('hostname', '')), '.'));
                if (!preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host)) {
                    throw new ValidationException(['webmail_hostname' => 'Enter the full host name webmail answers on, e.g. webmail.example.com.']);
                }
                $params['hostname'] = $host;
            }
            $res = (array) $this->agent->call('mail.webmail_configure', $params, 180);
            $this->audit->record('mail.webmail_configure', 'server', 'mail', AuditLogger::SUCCESS, $params);
            return $enabled ? 'Webmail is on at ' . (string) ($res['url'] ?? '') . '. ' . implode(' ', array_map('strval', array_slice((array) ($res['notes'] ?? []), 1))) : 'Webmail is off.';
        });
    }

    /** Sending mail on port 465 (SMTP over TLS from the first byte), next to 587 with STARTTLS. */
    public function smtps(Request $request): Response
    {
        return $this->act($request, '/mail', function () use ($request): string {
            $enabled = $request->input('enabled') === '1';
            $this->agent->call('mail.smtps_set', ['enabled' => $enabled], 120);
            $this->audit->record('mail.smtps_set', 'server', 'mail', AuditLogger::SUCCESS, ['enabled' => $enabled]);
            return $enabled ? 'Sending on port 465 is on. In a mail app choose SMTP port 465 with SSL/TLS.' : 'Sending on port 465 is off.';
        });
    }

    public function store(Request $request): Response
    {
        $id = 0;
        // The website's own set-up page may ask to get errors back (only that page).
        $back = preg_match('#^/sites/\d+/mail$#', $request->string('return_to')) === 1 ? $request->string('return_to') : '/mail';
        $res = $this->act($request, $back, function () use ($request, &$id): string {
            $id = $this->mail->addDomain($request->all(), $this->user($request));
            $row = $this->mail->domain($id, $this->user($request));
            if ($row !== null) {
                $this->namesAuto->prepare($row);
            }
            return 'Email is hosted for the domain. Publish the DNS records below.';
        });
        return $id > 0 ? Response::redirect('/mail/domains/' . $id) : $res;
    }

    public function show(Request $request, string $id): Response
    {
        $domain = $this->mail->domain((int) $id, $this->user($request));
        if ($domain === null) {
            return $this->render('errors/error', ['title' => 'Mail domain not found', 'message' => 'This mail domain does not exist or you do not have access to it.', 'status' => 404], 404);
        }
        $status = $this->mail->status();
        $sizes = [];
        foreach ((array) ($status['mailboxes'] ?? []) as $m) {
            $sizes[(string) ((array) $m)['address']] = (int) ((array) $m)['bytes'];
        }
        $host = (string) ($status['hostname'] ?? '');
        return $this->render('mail/domain', [
            'domain' => $domain, 'mailboxes' => $this->mail->mailboxes((int) $domain['id']), 'aliases' => $this->mail->aliases((int) $domain['id']),
            'names' => $this->mail->namesStatus($domain), 'namesRecords' => $this->mail->namesDnsRecords($domain),
            'records' => $this->mail->dnsRecords($domain, $host), 'host' => $host, 'sizes' => $sizes, 'webmail' => (array) ($status['webmail'] ?? []), 'smtps' => !empty($status['smtps']),
            'secret' => $this->session->pullFlash('secret'), 'edit' => (int) $request->query('edit', 0),
            // The website this domain belongs to, when the user may see it: the page then keeps its menu.
            'site' => (int) ($domain['website_id'] ?? 0) > 0 ? $this->sites->find($this->server->id(), (int) $domain['website_id'], $this->user($request)) : null,
        ]);
    }

    /** @param callable(array<string, mixed>): string $fn */
    private function domainAct(Request $request, string $id, callable $fn): Response
    {
        $domain = $this->mail->domain((int) $id, $this->user($request));
        if ($domain === null) {
            return $this->redirectWithError('/mail', 'Mail domain not found.');
        }
        return $this->act($request, '/mail/domains/' . (int) $domain['id'], static fn (): string => $fn($domain));
    }

    public function publishDns(Request $request, string $id): Response
    {
        return $this->domainAct($request, $id, function (array $domain) use ($request): string {
            $n = $this->mail->publishDns($domain, (string) ($this->mail->status()['hostname'] ?? ''), $this->user($request));
            return $n > 0 ? $n . ' record(s) added to the DNS zone.' : 'The DNS zone already has these records.';
        });
    }

    public function namesOn(Request $request, string $id): Response
    {
        if (!\NimVor\Hosting\Scope::isAll($this->user($request))) {
            return $this->redirectWithError('/mail/domains/' . (int) $id, 'Only administrators can change a domain\'s mail names.');
        }
        return $this->domainAct($request, $id, function (array $domain) use ($request): string {
            $added = $this->mail->publishNamesDns($domain, $this->user($request));
            $job = $this->mail->enableNames($domain, (string) ($this->user($request)['email'] ?? ''));
            $this->namesAuto->turnedOn((int) $domain['id']);
            if ($job !== '') {
                $this->jobs->track($job, 'Mail names for ' . $domain['domain'], 'mail_domain', (string) $domain['id'], $this->userId($request));
                $this->flashJob($job);
            }
            return 'Getting the certificate for mail.' . $domain['domain'] . ' and webmail.' . $domain['domain'] . '.' . ($added > 0 ? ' ' . $added . ' DNS record(s) were added to the zone.' : '');
        });
    }

    public function namesOff(Request $request, string $id): Response
    {
        if (!\NimVor\Hosting\Scope::isAll($this->user($request))) {
            return $this->redirectWithError('/mail/domains/' . (int) $id, 'Only administrators can change a domain\'s mail names.');
        }
        return $this->domainAct($request, $id, function (array $domain): string {
            $this->mail->disableNames($domain);
            $this->namesAuto->turnedOff((int) $domain['id']);
            return 'The domain uses the server\'s host name for mail again.';
        });
    }

    /** Checks the domain's public DNS for email (JSON for the domain page). */
    public function dnsCheck(Request $request, string $id): Response
    {
        $domain = $this->mail->domain((int) $id, $this->user($request));
        if ($domain === null) {
            return Response::json(['error' => 'Mail domain not found.'], 404);
        }
        $ip = $this->overview->serverIp();
        try {
            $res = (array) $this->agent->call('mail.auth_check', [
                'domain' => (string) $domain['domain'],
                'hostname' => (string) ($this->mail->status()['hostname'] ?? ''),
                'ips' => $ip !== null ? [$ip] : [],
                'dkim_selector' => (string) $domain['dkim_selector'],
                'dkim_txt' => (string) $domain['dkim_txt'],
                'routing' => (string) ($domain['routing'] ?? 'local'),
            ], 60);
        } catch (AgentException $e) {
            return Response::json(['error' => $e->getMessage()], 502);
        }
        return Response::json(['checks' => array_values((array) ($res['checks'] ?? [])), 'simulated' => !empty($res['simulated'])]);
    }

    public function saveMailbox(Request $request, string $id, ?string $mailbox = null): Response
    {
        return $this->domainAct($request, $id, function (array $domain) use ($request, $mailbox): string {
            $pw = $this->mail->saveMailbox($domain, $mailbox !== null ? (int) $mailbox : null, $request->all());
            $address = ($mailbox !== null ? '' : strtolower(trim($request->string('local')))) . '@' . $domain['domain'];
            if ($pw !== null) {
                $this->session->flash('secret', ['title' => 'Mailbox password', 'user' => $mailbox !== null ? 'the mailbox' : $address, 'password' => $pw]);
            }
            return $mailbox !== null ? 'Mailbox saved.' : 'Mailbox ' . $address . ' created.';
        });
    }

    public function updateMailbox(Request $request, string $id, string $mailbox): Response
    {
        return $this->saveMailbox($request, $id, $mailbox);
    }

    public function deleteMailbox(Request $request, string $id, string $mailbox): Response
    {
        return $this->domainAct($request, $id, function (array $domain) use ($request, $mailbox): string {
            $this->mail->deleteMailbox($domain, (int) $mailbox, $request->string('confirm'));
            return 'Mailbox deleted. Its mail was moved to the server\'s trash folder.';
        });
    }

    public function saveAlias(Request $request, string $id): Response
    {
        return $this->domainAct($request, $id, function (array $domain) use ($request): string {
            $this->mail->saveAlias($domain, $request->all());
            return 'Alias saved.';
        });
    }

    public function deleteAlias(Request $request, string $id, string $alias): Response
    {
        return $this->domainAct($request, $id, function (array $domain) use ($alias): string {
            $this->mail->deleteAlias($domain, (int) $alias);
            return 'Alias deleted.';
        });
    }

    public function delete(Request $request, string $id): Response
    {
        $domain = $this->mail->domain((int) $id, $this->user($request));
        if ($domain === null) {
            return $this->redirectWithError('/mail', 'Mail domain not found.');
        }
        try {
            $this->mail->removeDomain($domain, $request->string('confirm'));
        } catch (ValidationException $e) {
            return $this->backWithErrors('/mail/domains/' . (int) $domain['id'], $e, []);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/mail/domains/' . (int) $domain['id'], $e);
        }
        return $this->redirectWithSuccess('/mail', 'Email is no longer hosted for ' . $domain['domain'] . '.');
    }

    public function site(Request $request, string $id): Response
    {
        $user = $this->user($request);
        $site = $this->sites->find($this->server->id(), (int) $id, $user);
        if ($site === null) {
            return $this->redirectWithError('/websites', 'Website not found.');
        }
        $d = $this->mail->forWebsite((int) $site['id']);
        if ($d !== null && $this->mail->domain((int) $d['id'], $user) !== null) {
            return Response::redirect('/mail/domains/' . (int) $d['id']);
        }
        if ($d !== null) {
            // Hosted, but by someone else's account: nothing to set up here.
            return $this->redirectWithError('/sites/' . (int) $site['id'], 'Email for this domain is managed by another account.');
        }
        $status = $this->mail->status();
        return $this->render('mail/site_setup', [
            'site' => $site, 'status' => $status,
            'ready' => !empty($status['configured']) && !empty(((array) ($status['running'] ?? []))['postfix']),
        ]);
    }
}
