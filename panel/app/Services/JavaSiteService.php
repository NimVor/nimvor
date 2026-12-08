<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Support\UserFacingException;

/** A Java (Tomcat) website: Tomcat's state and putting a web archive (.war) from the website's folder into it. */
final class JavaSiteService
{
    public function __construct(
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
    ) {
    }

    /** @return array<string, mixed>|null null when the agent could not answer */
    public function tomcat(): ?array
    {
        try {
            return (array) $this->agent->call('tomcat.status');
        } catch (AgentException) {
            return null;
        }
    }

    /** A relative path to a .war inside the website's folder, or an error text. */
    public static function archivePath(string $rel): string
    {
        $rel = trim(str_replace('\\', '/', $rel), '/');
        if ($rel === '' || !str_ends_with(strtolower($rel), '.war') || preg_match('#^[A-Za-z0-9._ /-]+$#', $rel) !== 1 || preg_match('#(^|/)\.\.?(/|$)#', $rel) === 1) {
            throw new UserFacingException('Give the path of a .war file inside this website\'s folder, for example public_html/app.war.');
        }
        return $rel;
    }

    /**
     * @param array<string, mixed> $site
     * @return string a message for the user
     */
    public function deploy(array $site, string $rel): string
    {
        $rel = self::archivePath($rel);
        $context = WebsiteService::javaContext($site);
        try {
            $this->agent->call('tomcat.deploy', ['root' => (string) $site['root'], 'war' => rtrim((string) $site['root'], '/') . '/' . $rel, 'context' => $context], 300);
        } catch (AgentException $e) {
            $this->audit->record('java.deploy', 'website', (string) $site['id'], AuditLogger::FAILURE, ['domain' => $site['domain'], 'war' => $rel]);
            throw new UserFacingException($e->getMessage());
        }
        $this->audit->record('java.deploy', 'website', (string) $site['id'], AuditLogger::SUCCESS, ['domain' => $site['domain'], 'war' => $rel, 'context' => $context]);
        return 'The archive was handed to Tomcat as “' . $context . '”. Tomcat unpacks and starts it in a few seconds; reload the website then.';
    }

    /** @param array<string, mixed> $site */
    public function undeploy(array $site): string
    {
        $context = WebsiteService::javaContext($site);
        try {
            $this->agent->call('tomcat.undeploy', ['context' => $context]);
        } catch (AgentException $e) {
            throw new UserFacingException($e->getMessage());
        }
        $this->audit->record('java.undeploy', 'website', (string) $site['id'], AuditLogger::SUCCESS, ['domain' => $site['domain'], 'context' => $context]);
        return 'The application “' . $context . '” was removed from Tomcat. Your archive in the website folder is untouched.';
    }
}
