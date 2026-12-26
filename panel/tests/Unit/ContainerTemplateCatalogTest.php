<?php

declare(strict_types=1);

namespace NimVor\Tests\Unit;

use NimVor\Services\ContainerTemplateCatalog as C;
use PHPUnit\Framework\TestCase;

/** Rules every template has to follow, checked on the text of its compose file (the agent checks the resolved file again when it is deployed). */
final class ContainerTemplateCatalogTest extends TestCase
{
    public function testTheCatalogHasTheTemplatesThatWereAskedFor(): void
    {
        $want = ['wordpress', 'nextcloud', 'ghost', 'gitea', 'postgresql', 'mariadb', 'mysql', 'redis', 'mongodb', 'adminer', 'phpmyadmin', 'n8n', 'uptime-kuma', 'grafana', 'prometheus', 'jellyfin', 'vaultwarden', 'rabbitmq', 'node-red', 'metabase'];
        self::assertSame([], array_values(array_diff($want, array_keys(C::all()))));
        foreach (C::all() as $slug => $t) {
            foreach (['title', 'category', 'description', 'image', 'needs', 'fields', 'storage', 'compose', 'runtimes', 'slug'] as $k) {
                self::assertArrayHasKey($k, $t, "$slug $k");
            }
            self::assertArrayHasKey($t['category'], C::CATEGORIES, $slug);
            self::assertSame(['docker'], $t['runtimes'], $slug);
            self::assertTrue($t['logo'] === null || is_file(dirname(__DIR__, 2) . '/public/assets/img/' . $t['logo']), "$slug: the logo file is missing");
        }
    }

    public function testEveryImageIsPinnedToAVersion(): void
    {
        foreach (C::all() as $slug => $t) {
            // An image may be written once with an anchor and used again by its name; aliases repeat the pinned one.
            preg_match_all('/^\s+image:\s*(?:&\w+\s+)?([^*\s]\S*)\s*$/m', $t['compose'], $m);
            self::assertNotEmpty($m[1], $slug);
            foreach ($m[1] as $img) {
                self::assertMatchesRegularExpression('/:[0-9v][A-Za-z0-9._-]*$/', $img, "$slug: $img has no fixed version");
                self::assertStringNotContainsString(':latest', $img, $slug);
            }
        }
    }

    public function testPortsAreOnLoopbackAndComeFromPortFields(): void
    {
        foreach (C::all() as $slug => $t) {
            $portKeys = array_column(array_filter($t['fields'], static fn (array $f): bool => $f['type'] === 'port'), 'key');
            preg_match_all('/^\s+- "([^"]+)"\s*$/m', $t['compose'], $m);
            $ports = array_filter($m[1], static fn (string $l): bool => str_contains($l, ':') && preg_match('/\d$/', $l) === 1 && !str_contains($l, '/'));
            foreach ($ports as $line) {
                self::assertMatchesRegularExpression('/^127\.0\.0\.1:\$\{([A-Z_]+)\}:\d+$/', $line, "$slug: $line");
                preg_match('/\$\{([A-Z_]+)\}/', $line, $k);
                self::assertContains($k[1], $portKeys, "$slug: $line is not a port field");
            }
            foreach ($portKeys as $k) {
                self::assertStringContainsString('${' . $k . '}', $t['compose'], "$slug: port field $k is unused");
            }
            if ($t['web_port'] !== null) {
                self::assertContains($t['web_port'], $portKeys, $slug);
            }
        }
    }

    public function testNoTemplateAsksForAnythingThatGivesAccessToTheHost(): void
    {
        foreach (C::all() as $slug => $t) {
            foreach (['privileged', 'cap_add', 'devices:', 'network_mode', 'pid:', 'ipc:', 'userns', 'build:', 'include:', 'extends:', 'volumes_from', 'security_opt', 'sysctls', 'docker.sock'] as $bad) {
                self::assertStringNotContainsString($bad, $t['compose'], "$slug uses $bad");
            }
            // No host folder is mounted: every volume source is a named volume declared at the end.
            preg_match_all('/^\s+- ([^\s:]+):\/[^\s]*\s*$/m', $t['compose'], $m);
            foreach ($m[1] as $src) {
                self::assertDoesNotMatchRegularExpression('#^[./~]#', $src, "$slug mounts a folder: $src");
                self::assertMatchesRegularExpression('/^\s{2}' . preg_quote($src, '/') . ': \{\}\s*$/m', $t['compose'], "$slug: volume $src is not declared");
            }
        }
    }

    public function testEverySettingIsAFieldAndEveryFieldIsUsed(): void
    {
        foreach (C::all() as $slug => $t) {
            $keys = array_column($t['fields'], 'key');
            self::assertSame(count($keys), count(array_unique($keys)), "$slug: duplicate field");
            preg_match_all('/\$\{([A-Za-z_]+)\}/', $t['compose'], $m);
            self::assertSame([], array_values(array_diff(array_unique($m[1]), $keys)), "$slug uses a variable that is not a field");
            self::assertSame([], array_values(array_diff($keys, $m[1])), "$slug has a field nothing uses");
            foreach ($t['fields'] as $f) {
                self::assertContains($f['type'], ['text', 'password', 'port', 'select'], $slug);
                self::assertMatchesRegularExpression('/^[A-Z][A-Z0-9_]*$/', $f['key'], $slug);
            }
        }
    }

    public function testEveryServiceRestartsAndNoPasswordIsWrittenInTheFile(): void
    {
        foreach (C::all() as $slug => $t) {
            // A one-time step ends, and is only allowed when another service waits for it to succeed.
            $once = substr_count($t['compose'], "\n    restart: \"no\"");
            self::assertSame($once, substr_count($t['compose'], 'condition: service_completed_successfully'), "$slug: a one-time service nothing waits for");
            self::assertSame(substr_count($t['compose'], "\n    image:"), substr_count($t['compose'], "\n    restart: unless-stopped") + $once, "$slug: a service has no restart policy");
            foreach ($t['fields'] as $f) {
                if ($f['type'] === 'password') {
                    preg_match_all('/(PASSWORD|PASS|TOKEN|KEY|SECRET)[A-Z_]*:\s*(.+)$/m', $t['compose'], $m);
                    foreach ($m[2] as $val) {
                        self::assertStringStartsWith('${', trim($val), "$slug writes a secret into the file: $val");
                    }
                }
            }
        }
    }

    public function testEnvIsBuiltFromValidValuesAndRejectsTheRest(): void
    {
        $t = C::find('postgresql');
        $ok = C::env($t, ['DB_PORT' => '24001', 'DB_USER' => 'postgres', 'DB_PASSWORD' => 'AbCdEfGhJkLmNpQr23456789']);
        self::assertSame([], $ok['errors']);
        self::assertSame("DB_PORT=24001\nDB_USER=postgres\nDB_PASSWORD=AbCdEfGhJkLmNpQr23456789\n", $ok['env']);
        $bad = C::env($t, ['DB_PORT' => '80', 'DB_USER' => "x\nEVIL=1", 'DB_PASSWORD' => 'short']);
        self::assertSame(['DB_PORT', 'DB_USER', 'DB_PASSWORD'], array_keys($bad['errors']));
        $bad = C::env($t, ['DB_PORT' => '24001; id', 'DB_USER' => 'a b', 'DB_PASSWORD' => 'pass word pass word 1']);
        self::assertCount(3, $bad['errors']);
        $v = C::find('vaultwarden');
        $vals = ['WEB_PORT' => '24002', 'DOMAIN' => 'http://localhost', 'SIGNUPS_ALLOWED' => 'maybe', 'ADMIN_TOKEN' => C::password()];
        self::assertArrayHasKey('SIGNUPS_ALLOWED', C::env($v, $vals)['errors']);
        // A value that would break out of the .env line or the compose file is not accepted by any text field.
        foreach (C::all() as $slug => $tpl) {
            foreach ($tpl['fields'] as $f) {
                if ($f['type'] !== 'text') {
                    continue;
                }
                foreach (["a\nB=1", 'a"b', 'a$b', 'a`b`', 'a;b', "a'b", 'a\\b'] as $evil) {
                    $vals = [];
                    foreach ($tpl['fields'] as $g) {
                        $vals[$g['key']] = $g['type'] === 'password' ? C::password() : ($g['type'] === 'port' ? '24005' : ($g['type'] === 'select' ? array_key_first($g['options']) : ($g['default'] ?: 'ok')));
                    }
                    $vals[$f['key']] = $evil;
                    self::assertArrayHasKey($f['key'], C::env($tpl, $vals)['errors'], "$slug {$f['key']} accepts " . json_encode($evil));
                }
            }
        }
    }

    public function testGeneratedPasswordsAreStrongAndDifferent(): void
    {
        $a = C::password();
        $b = C::password();
        self::assertMatchesRegularExpression('/^[A-Za-z0-9]{24}$/', $a);
        self::assertNotSame($a, $b);
    }

    public function testSearchAndCategories(): void
    {
        self::assertContains('MariaDB', array_column(C::search('maria', ''), 'title'));
        self::assertSame(['Adminer', 'phpMyAdmin'], array_column(C::search('', 'tools'), 'title') === [] ? [] : array_values(array_intersect(array_column(C::search('', 'tools'), 'title'), ['Adminer', 'phpMyAdmin'])));
        self::assertNotEmpty(C::search('', 'database'));
        foreach (C::search('', 'database') as $t) {
            self::assertSame('database', $t['category']);
        }
        self::assertSame([], C::search('zzzz-nothing', ''));
    }

    public function testEveryTemplateKnowsTheVersionItShipsWith(): void
    {
        foreach (\NimVor\Services\ContainerTemplateCatalog::MAIN_IMAGE as $slug => $image) {
            self::assertNotSame('', \NimVor\Services\ContainerTemplateCatalog::defaultVersion($slug), $slug);
        }
    }
}
