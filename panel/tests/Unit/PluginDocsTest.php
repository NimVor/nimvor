<?php

declare(strict_types=1);

namespace NimVor\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The plugin developer guide (docs/plugins/development) is only worth having if it is true. These checks keep it tied to the source:
 * every event it lists is raised, every event that is raised is listed, the agent's action list is generated, the PHP in it is valid, and
 * every link goes somewhere.
 */
final class PluginDocsTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return list<string> */
    private static function pages(): array
    {
        return glob(self::root() . '/docs/plugins/development/*.md') ?: [];
    }

    public function testTheGuideHasEveryPageTheNavigationNames(): void
    {
        $names = array_map(static fn (string $p): string => basename($p, '.md'), self::pages());
        foreach (['README', 'architecture', 'getting-started', 'manifest', 'plugincontext', 'routes', 'navigation', 'permissions', 'events', 'agent-api', 'agent-actions', 'database', 'settings', 'audit', 'licensing', 'views', 'examples', 'security', 'best-practices', 'publishing', 'reference'] as $n) {
            self::assertContains($n, $names, $n);
        }
    }

    public function testTheGeneratedPagesAreUpToDate(): void
    {
        exec('php ' . escapeshellarg(self::root() . '/scripts/plugin-docs.php') . ' --check 2>&1', $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
    }

    public function testTheEventsTheGuideListsAreExactlyTheEventsThePanelRaises(): void
    {
        $raised = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root() . '/panel/app', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (str_ends_with((string) $f, '.php') && preg_match_all("/events->dispatch\\('([a-z_.]+)'/", (string) file_get_contents((string) $f), $m)) {
                array_push($raised, ...$m[1]);
            }
        }
        $raised = array_values(array_unique($raised));
        sort($raised);
        $doc = (string) file_get_contents(self::root() . '/docs/plugins/development/events.md');
        $section = substr($doc, (int) strpos($doc, '## The events that exist'), (int) (strpos($doc, '### The `website` payload') - strpos($doc, '## The events that exist')));
        preg_match_all('/^\| `([a-z_.]+)` \|/m', $section, $m);
        $listed = array_values(array_unique($m[1]));
        sort($listed);
        self::assertSame($raised, $listed, 'events.md must list exactly the events the panel raises');
    }

    public function testEveryExamplePluginTheGuideNamesExists(): void
    {
        foreach (['example-status', 'example-backup-notifier', 'example-activity-log', 'example-licensed'] as $p) {
            self::assertFileExists(self::root() . '/plugins/' . $p . '/plugin.json', $p);
            self::assertFileExists(self::root() . '/plugins/' . $p . '/plugin.php', $p);
        }
    }

    public function testEveryPhpBlockIsValidPhpAndEveryJsonBlockIsValidJson(): void
    {
        $n = 0;
        foreach (array_merge(self::pages(), [self::root() . '/docs/plugins/README.md']) as $page) {
            preg_match_all('/```(php|json)\n(.*?)\n```/s', (string) file_get_contents($page), $m, PREG_SET_ORDER);
            foreach ($m as $i => [, $lang, $code]) {
                $n++;
                $where = basename($page) . ' block ' . ($i + 1);
                if ($lang === 'json') {
                    $ok = json_decode($code) !== null || json_decode('{' . $code . '}') !== null;
                    self::assertTrue($ok, $where . ' is not valid JSON');
                    continue;
                }
                $file = tempnam(sys_get_temp_dir(), 'docphp');
                file_put_contents($file, str_starts_with(ltrim($code), '<?php') ? $code : (str_starts_with(ltrim($code), '<') ? $code : "<?php\n" . $code));
                exec('php -l ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
                @unlink($file);
                self::assertSame(0, $rc, $where . ': ' . implode(' ', $out) . "\n" . $code);
                $out = [];
            }
        }
        self::assertGreaterThan(40, $n, 'the guide should have many code examples');
    }

    public function testEveryLinkBetweenThePagesGoesToAPage(): void
    {
        foreach (self::pages() as $page) {
            preg_match_all('/\]\(([^)#\s]+\.md)(?:#[^)]*)?\)/', (string) file_get_contents($page), $m);
            foreach ($m[1] as $target) {
                if (str_starts_with($target, 'http')) {
                    continue;
                }
                self::assertFileExists(dirname($page) . '/' . $target, basename($page) . ' links to ' . $target);
            }
        }
    }

    public function testTheGuideNeverCallsAnActionOrMethodThatDoesNotExist(): void
    {
        $actions = (string) file_get_contents(self::root() . '/agent/api/openapi.yaml');
        foreach (self::pages() as $page) {
            if (basename($page) === 'agent-actions.md') {
                continue;
            }
            preg_match_all("/->call\\('([a-z][a-z0-9_.]+)'/", (string) file_get_contents($page), $m);
            foreach (array_unique($m[1]) as $a) {
                self::assertStringContainsString("  {$a}: {", $actions, basename($page) . " calls the agent action {$a}, which does not exist");
            }
        }
        // The PluginContext methods the guide names are the real ones.
        $methods = (new \ReflectionClass(\NimVor\Plugins\PluginContext::class))->getMethods(\ReflectionMethod::IS_PUBLIC);
        $public = array_values(array_filter(array_map(static fn (\ReflectionMethod $m): string => $m->getName(), $methods), static fn (string $n): bool => !in_array($n, ['__construct', 'rollback'], true)));
        sort($public);
        self::assertSame(['agent', 'audit', 'db', 'nav', 'on', 'render', 'route', 'setSetting', 'setting'], $public, 'PluginContext changed: update docs/plugins/development/plugincontext.md and reference.md');
    }
}
