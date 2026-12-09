<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Database\Connection;
use NimVor\Hosting\Scope;
use NimVor\Mail\Mailer;
use NimVor\Mail\MailException;

/** Helping a new customer get started: an optional welcome email (never with a password) and a short checklist on their Websites page. */
final class OnboardingService
{
    public function __construct(
        private readonly Connection $db,
        private readonly Mailer $mailer,
        private readonly SettingsService $settings,
    ) {
    }

    public function welcomeEnabled(): bool
    {
        return $this->settings->bool('welcome_email');
    }

    /**
     * Sends the welcome email when it is turned on and the account has an address. The password is never in it: the person who made the
     * account hands it over. Returns whether a message was sent.
     *
     * @param array<string, mixed> $user
     */
    public function sendWelcome(array $user, string $fallbackUrl = ''): bool
    {
        $email = (string) ($user['email'] ?? '');
        if (!$this->welcomeEnabled() || $email === '' || !$this->mailer->configured()) {
            return false;
        }
        $name = $this->settings->string('panel_name');
        $url = rtrim($this->settings->string('panel_url') !== '' ? $this->settings->string('panel_url') : $fallbackUrl, '/');
        $ns = trim($this->settings->string('dns_nameservers'));
        $lines = ["Welcome to {$name}!", '', "Your account \"{$user['username']}\" is ready."];
        if ($url !== '') {
            $lines[] = 'Sign in at: ' . $url;
        }
        $lines[] = 'Your password was given to you by whoever created the account; you can change it after signing in.';
        $lines[] = '';
        $lines[] = 'To get started:';
        $lines[] = '  1. Add your website.';
        $lines[] = '  2. Turn on HTTPS for it.';
        $lines[] = '  3. Take a first backup.';
        $lines[] = '  4. Turn on two-factor sign-in (Profile).';
        if ($ns !== '') {
            $lines[] = '';
            $lines[] = 'To use our DNS, point your domain\'s name servers to: ' . $ns;
        }
        try {
            $this->mailer->send([$email], "Welcome to {$name}", implode("\n", $lines));
        } catch (MailException) {
            return false;
        }
        return true;
    }

    /**
     * The getting-started steps of a customer and whether each is done.
     *
     * @param array<string, mixed> $user
     * @return list<array{key: string, label: string, done: bool, url: string}>
     */
    public function checklist(array $user): array
    {
        $id = (int) ($user['id'] ?? 0);
        [$cond, $params] = Scope::condition($user, 'w.owner_id');
        $sites = (int) $this->db->scalar("SELECT COUNT(*) FROM websites w WHERE {$cond}", $params);
        $https = (int) $this->db->scalar("SELECT COUNT(*) FROM websites w WHERE w.https = 1 AND {$cond}", $params);
        $backups = (int) $this->db->scalar("SELECT COUNT(*) FROM backups b JOIN websites w ON w.id = b.website_id WHERE b.status = 'completed' AND {$cond}", $params);
        $twoFactor = (int) $this->db->scalar('SELECT COUNT(*) FROM user_two_factor WHERE user_id = ?', [$id]) > 0;
        return [
            ['key' => 'website', 'label' => 'Add your website', 'done' => $sites > 0, 'url' => '/websites/new'],
            ['key' => 'https', 'label' => 'Turn on HTTPS', 'done' => $https > 0, 'url' => '/ssl'],
            ['key' => 'backup', 'label' => 'Take a first backup', 'done' => $backups > 0, 'url' => '/backups'],
            ['key' => 'two_factor', 'label' => 'Turn on two-factor sign-in', 'done' => $twoFactor, 'url' => '/profile'],
        ];
    }
}
