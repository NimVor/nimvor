<?php

declare(strict_types=1);

namespace NimVor\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use NimVor\Http\Router;
use NimVor\Http\Session\ArraySession;
use NimVor\Security\Csrf;
use NimVor\View\View;

final class ViewTest extends TestCase
{
    private View $view;

    protected function setUp(): void
    {
        $router = new Router();
        (require dirname(__DIR__, 2) . '/routes/web.php')($router);
        $base = dirname(__DIR__, 2);
        $this->view = new View($base . '/resources/views', $router, new Csrf(new ArraySession()), $base . '/public');
    }

    public function testRejectsTraversalInTemplateNames(): void
    {
        $this->expectException(RuntimeException::class);
        $this->view->render('../config/app', [], null);
    }

    public function testErrorTemplateEscapesOutput(): void
    {
        $html = $this->view->render('errors/error', ['title' => '<b>x</b>', 'message' => '<script>alert(1)</script>', 'status' => 500], null);
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testStatusBadgeEscapesLabel(): void
    {
        self::assertStringContainsString('text-bg-success', $this->view->statusBadge('running'));
        self::assertStringNotContainsString('<i>', $this->view->statusBadge('x', '<i>'));
    }

    public function testPermissionCheckerDefaultsToDeny(): void
    {
        self::assertFalse($this->view->can('dashboard.view'));
        $this->view->setPermissionChecker(static fn (string $p): bool => $p === 'dashboard.view');
        self::assertTrue($this->view->can('dashboard.view'));
    }

    public function testEveryNamedRouteInTheSidebarExists(): void
    {
        $this->view->share('current_path', '/');
        $this->view->setPermissionChecker(static fn (): bool => true);
        $html = $this->view->partial('partials/sidebar');
        self::assertStringContainsString('href="/websites"', $html);
        self::assertStringNotContainsString('is-planned', $html, 'every sidebar entry is implemented');
    }

    /**
     * The panel's Content-Security-Policy has style-src 'self': a style="..." attribute in a template is dropped by the
     * browser (the SQL editor's box lost its height that way, and the editor's own styles, which CodeMirror adds as a
     * <style> element, were blocked too). The PostgreSQL pages are kept free of them: sizes go into nimvor.css, and a
     * width that comes from data uses data-width.
     */
    public function testPostgresViewsUseNoInlineStyleAttributes(): void
    {
        $dir = dirname(__DIR__, 2) . '/resources/views/postgres';
        $offenders = [];
        foreach (glob($dir . '/*.php') ?: [] as $file) {
            // Without the PHP blocks, so that the end of a PHP block inside a tag does not end the tag early.
            $html = (string) preg_replace('/<\?.*?\?>/s', '', (string) file_get_contents($file));
            if (preg_match('/<[a-z][^>]*\sstyle\s*=/i', $html)) {
                $offenders[] = basename($file);
            }
        }
        self::assertSame([], $offenders, 'inline style attributes are blocked by the Content-Security-Policy');
    }

    /**
     * The SQL editor is mounted in a shadow root: there CodeMirror applies its styles as constructed stylesheets, which
     * the Content-Security-Policy allows. Mounted in the page, it adds a <style> element, which is blocked, and the
     * editor shows without its layout.
     */
    public function testSqlEditorIsMountedInAShadowRootBecauseOfTheStylePolicy(): void
    {
        $root = dirname(__DIR__, 2);
        self::assertStringContainsString('attachShadow', (string) file_get_contents($root . '/assets-src/sql-editor/entry.js'));
        self::assertStringContainsString('attachShadow', (string) file_get_contents($root . '/public/assets/vendor/codemirror/sql-editor.min.js'), 'rebuild the bundle: scripts/build-sql-editor.sh');
    }

    /**
     * The Content-Security-Policy forbids inline scripts (script-src 'self'),
     * so a template must never carry an inline <script> block; page behaviour
     * belongs in an external asset loaded from the panel. Only <script src=…>
     * (and JSON data blocks, which do not execute) are allowed.
     */
    /** The strict Content-Security-Policy blocks inline event handlers (onchange="…"); they silently do nothing. */
    public function testNoViewUsesInlineEventHandlers(): void
    {
        $dir = dirname(__DIR__, 2) . '/resources/views';
        $offenders = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() === 'php' && preg_match('/<[a-z][^>]*\s(on(?:click|change|submit|input|load|error|keyup|keydown|keypress|focus|blur|mouseover|mouseout|dblclick))\s*=/i', (string) file_get_contents($file->getPathname()))) {
                $offenders[] = str_replace($dir . '/', '', $file->getPathname());
            }
        }
        self::assertSame([], $offenders, 'Inline event handlers are blocked by the CSP; use a data-* attribute and a delegated handler in nimvor.js');
    }

    public function testNoViewUsesInlineScripts(): void
    {
        $dir = dirname(__DIR__, 2) . '/resources/views';
        $offenders = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            // Match a <script> opening tag whose attributes carry neither a
            // src nor a non-JavaScript type (e.g. application/json data).
            if (preg_match_all('/<script\b([^>]*)>/i', (string) file_get_contents($file->getPathname()), $m)) {
                foreach ($m[1] as $attrs) {
                    if (!preg_match('/\bsrc\s*=/i', $attrs) && !preg_match('/\btype\s*=\s*["\']?(?!text\/javascript|application\/javascript)[^"\'\s>]+/i', $attrs)) {
                        $offenders[] = str_replace($dir . '/', '', $file->getPathname());
                    }
                }
            }
        }
        self::assertSame([], $offenders, 'inline <script> blocks violate the Content-Security-Policy; move the code to an external asset');
    }

    public function testAFieldHintIsAnAccessibleInfoButtonWithItsTextInThePage(): void
    {
        $html = $this->view->hint('Letters & digits <only>.', 'Host name');
        self::assertStringContainsString('class="nim-hint"', $html);
        self::assertStringContainsString('data-nim-hint', $html);
        self::assertStringContainsString('type="button"', $html, 'it never submits the form');
        self::assertStringContainsString('aria-label="More about Host name"', $html);
        self::assertStringContainsString('aria-expanded="false"', $html);
        self::assertMatchesRegularExpression('/aria-describedby="(nim-hint-[a-f0-9]+-1)".*id="\1" hidden>/s', $html, 'the text is in the page for screen readers');
        self::assertStringContainsString('Letters &amp; digits &lt;only&gt;.', $html, 'the text is escaped');
        self::assertStringNotContainsString('<only>', $html);
    }

    public function testFieldHintsHaveUniqueIdsAndEmptyTextHasNoHint(): void
    {
        $a = $this->view->hint('One');
        $b = $this->view->hint('Two');
        preg_match('/id="(nim-hint-[a-f0-9]+-\d+)"/', $a, $ma);
        preg_match('/id="(nim-hint-[a-f0-9]+-\d+)"/', $b, $mb);
        self::assertNotSame($ma[1], $mb[1]);
        self::assertStringContainsString('aria-label="More information"', $a);
        self::assertSame('', $this->view->hint('   '));
    }

    public function testServiceLogosExistForTheMappedIds(): void
    {
        foreach (['dns', 'memcached', 'ssl', 'certbot', 'letsencrypt', 'clamav', 'malware', 'fail2ban', 'ftp', 'mail', 'firewall', 'nginx', 'redis'] as $id) {
            $html = $this->view->logo($id, 22, 'nim-logo-tile');
            self::assertStringContainsString('<img class="nim-logo nim-logo-tile" src="/assets/img/services/', $html, $id);
            self::assertStringContainsString('width="22" height="22" alt=""', $html, $id);
        }
        self::assertStringContainsString('letsencrypt.png', $this->view->logo('ssl'));
        self::assertStringContainsString('malware.png', $this->view->logo('clamav'));
        // Without a logo the caller keeps its own icon.
        foreach (['nothing', 'postfix'] as $id) {
            self::assertSame('', $this->view->logo($id), $id);
        }
    }
}
