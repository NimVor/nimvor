<?php

declare(strict_types=1);

namespace NimVorSite\Tests\Http;

use NimVorSite\Core\Request;
use NimVorSite\Core\Response;
use NimVorSite\Tests\Support\SiteTestCase;

/** The questions and answers knowledge base: content, structure, search markup, links, accessibility and feedback. */
final class QaTest extends SiteTestCase
{
    /** @return list<array<string, mixed>> */
    private function categories(): array
    {
        return $this->app->qa->categories();
    }

    private function vote(string $id, mixed $helpful, string $site = 'same-origin'): Response
    {
        $raw = json_encode(['id' => $id, 'helpful' => $helpful]);
        $req = new Request('POST', '/api/v1/qa/feedback', [], [], [], ['REMOTE_ADDR' => $this->ip, 'CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => $site], (string) $raw);
        return $this->app->handle($req);
    }

    public function testEveryCategoryHasEntriesAndIdsAreUnique(): void
    {
        $slugs = [];
        $ids = [];
        foreach ($this->categories() as $c) {
            $slugs[] = $c['slug'];
            self::assertNotSame([], $c['items'], $c['slug'] . ' has no questions');
            foreach ($c['items'] as $i) {
                self::assertArrayNotHasKey($i['id'], $ids, 'a repeated id: ' . $i['id']);
                $ids[$i['id']] = true;
                self::assertNotSame('', trim((string) $i['q']), $i['id']);
                self::assertGreaterThan(10, strlen((string) $i['text']), $i['id'] . ' has no answer');
            }
        }
        $questions = [];
        foreach ($this->categories() as $c) {
            foreach ($c['items'] as $i) {
                $key = strtolower((string) preg_replace('/[^a-z0-9]+/i', ' ', (string) $i['q']));
                self::assertArrayNotHasKey($key, $questions, 'the same question twice: ' . $i['q']);
                $questions[$key] = true;
            }
        }
        self::assertCount(14, $slugs);
        self::assertSame(['general', 'installation', 'desktop', 'server', 'web-servers', 'websites-php', 'applications', 'databases', 'email-dns', 'security', 'backups-updates', 'migration', 'troubleshooting', 'community'], $slugs);
    }

    public function testNoQuestionOfTheOriginalPageWasLost(): void
    {
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/qa-original.json'), true);
        self::assertCount(47, $fixture);
        $norm = static fn (string $s): string => strtolower((string) preg_replace('/[^a-z0-9]+/i', ' ', $s));
        $have = [];
        foreach ($this->categories() as $c) {
            foreach ($c['items'] as $i) {
                $have[$norm((string) $i['q'])] = true;
            }
        }
        // Questions whose wording was made clearer on purpose (the answer is the same question's answer): old => new.
        $renamed = ['Will NimVor change my firewall or my network?' => 'Will NimVor change my firewall or my network on a desktop?'];
        $missing = [];
        foreach ($fixture as $f) {
            $q = $renamed[$f['q']] ?? $f['q'];
            if (!isset($have[$norm((string) $q)])) {
                $missing[] = $f['q'];
            }
        }
        self::assertSame([], $missing, 'questions of the old page that are no longer there under the same words');
    }

    public function testThePageKeepsTheOldAnchorsAndShowsEveryQuestion(): void
    {
        $res = $this->get('/resources/community');
        self::assertSame(200, $res->status);
        foreach (['getting-started', 'installing-on-a-desktop-or-laptop', 'web-servers', 'websites-and-php', 'databases', 'email-and-dns', 'security', 'backups-and-updates', 'troubleshooting', 'community-and-source', 'source'] as $old) {
            self::assertStringContainsString('id="' . $old . '"', $res->body, 'the old anchor #' . $old . ' is gone');
        }
        foreach ($this->categories() as $c) {
            self::assertStringContainsString('id="' . $c['slug'] . '"', $res->body);
            foreach ($c['items'] as $i) {
                self::assertStringContainsString('id="' . $i['id'] . '"', $res->body, $i['id']);
            }
        }
    }

    public function testSearchCategoriesAndAccordionAreMarkedUpForTheScript(): void
    {
        $body = $this->get('/resources/community')->body;
        self::assertStringContainsString('src="/assets/js/qa.js', $body);
        self::assertStringContainsString('data-qa-input', $body);
        self::assertStringContainsString('<label class="sr-only" for="qa-q">', $body);
        self::assertSame(14, preg_match_all('/data-qa-block="/', $body), 'one block per category');
        self::assertSame(15, preg_match_all('/data-qa-cat="/', $body), 'every category plus "All"');
        $items = preg_match_all('/data-qa-item\b/', $body);
        self::assertSame($items, preg_match_all('/<details>/', $body), 'every question is a <details>');
        self::assertSame($items, preg_match_all('/<summary>/', $body));
        self::assertSame($items, preg_match_all('/data-keywords="/', $body), 'every question carries its extra search words');
        self::assertSame($items, preg_match_all('/data-qa-vote="/', $body), 'every answer asks "Was this helpful?"');
        self::assertStringContainsString('Popular questions', $body);
        // a command in an answer is searchable and has a copy button
        self::assertStringContainsString('data-copy', $body);
        self::assertStringContainsString('nimvor update', $body);
    }

    public function testMetadataSemanticsAndStructuredData(): void
    {
        $body = $this->get('/resources/community')->body;
        self::assertMatchesRegularExpression('#<title>Questions and answers[^<]+· NimVor</title>#', $body);
        self::assertMatchesRegularExpression('#<meta name="description" content="[^"]{80,}#', $body);
        self::assertStringContainsString('<link rel="canonical" href="https://nimvor.test/resources/community">', $body);
        self::assertSame(1, preg_match_all('/<h1[ >]/', $body), 'one h1');
        self::assertSame(14, preg_match_all('/<h2 id="h-/', $body), 'a heading for every category');
        self::assertStringContainsString('<article class="qa-item"', $body);
        self::assertStringNotContainsString('<script>', $body, 'no inline script');
        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $body, $m);
        $ld = json_decode($m[1] ?? '', true);
        self::assertSame('FAQPage', $ld['@type'] ?? '');
        self::assertNotEmpty($ld['mainEntity']);
        foreach ($ld['mainEntity'] as $q) {
            self::assertSame('Question', $q['@type']);
            self::assertNotSame('', $q['acceptedAnswer']['text']);
            self::assertStringContainsString((string) $q['name'], html_entity_decode($body, ENT_QUOTES | ENT_HTML5), 'the structured data names a question that is on the page');
        }
    }

    public function testEveryAnswerIsAccessibleMarkup(): void
    {
        $body = $this->get('/resources/community')->body;
        self::assertSame(0, preg_match('/<img(?![^>]*\balt=)/', $body), 'images need alt text');
        self::assertSame(0, preg_match('/<button(?![^>]*\btype=)/', $body), 'every button has a type');
        // the icon-only buttons are named
        self::assertStringContainsString('aria-label="Clear the search"', $body);
        self::assertStringContainsString('role="status"', $body);
        self::assertStringContainsString('aria-live="polite"', $body);
        self::assertStringContainsString('aria-label="Question categories"', $body);
        self::assertSame(0, preg_match('/<a [^>]*href=""[^>]*>/', $body));
    }

    public function testEveryInternalLinkInTheAnswersResolves(): void
    {
        $seen = [];
        $bad = [];
        foreach ($this->categories() as $c) {
            foreach ($c['items'] as $i) {
                $hrefs = array_column($i['related'], 1);
                preg_match_all('/href="(\/[^"#?]*)/', (string) $i['html'], $m);
                foreach (array_merge($hrefs, $m[1]) as $href) {
                    $href = (string) strtok((string) $href, '#?');
                    if (str_starts_with($href, '/resources/blog/')) {
                        if (!is_file(dirname(__DIR__, 2) . '/content/blog/' . substr($href, 16) . '.md')) {
                            $bad[] = $i['id'] . ' → ' . $href . ' (no such post)';
                        }
                        continue; // the tests start with an empty blog; the post file is what matters
                    }
                    if (isset($seen[$href]) || str_starts_with($href, '/assets/') || $href === '/docs' || str_starts_with($href, '/docs/') || $href === '/api-reference' || str_starts_with($href, '/api-reference/')) {
                        continue; // documentation is read from GitHub and has its own tests
                    }
                    $seen[$href] = $this->get($href)->status;
                    if ($seen[$href] >= 400) {
                        $bad[] = $i['id'] . ' → ' . $href . ' (' . $seen[$href] . ')';
                    }
                }
            }
        }
        self::assertSame([], $bad);
    }

    public function testDesktopAnswersStateTheVersionTheySafetyDependsOn(): void
    {
        foreach ($this->categories() as $c) {
            if ($c['slug'] !== 'desktop') {
                continue;
            }
            $withVersion = array_filter($c['items'], static fn (array $i): bool => $i['since'] !== '' || $i['min'] !== '');
            self::assertNotSame([], $withVersion, 'the desktop answers name the version that made desktop installs safe');
        }
    }

    public function testFeedbackIsAnonymousValidatedAndLimited(): void
    {
        $id = $this->app->qa->ids()[0];
        self::assertSame(200, $this->vote($id, true)->status);
        self::assertSame(1, (int) $this->app->db->scalar('SELECT COUNT(*) FROM qa_feedback WHERE question = ? AND helpful = 1', [$id]));
        self::assertSame(429, $this->vote($id, false)->status, 'one vote per question and visitor per day');
        $other = $this->app->qa->ids()[1];
        self::assertSame(422, $this->vote('no-such-question', true)->status);
        self::assertSame(422, $this->vote($other, 'yes')->status);
        self::assertSame(403, $this->vote($other, true, 'cross-site')->status);
        $cols = array_column($this->app->db->all('SHOW COLUMNS FROM qa_feedback'), 'Field');
        self::assertSame(['id', 'question', 'helpful', 'created_at'], $cols, 'nothing about the visitor is stored');
        self::assertSame(405, $this->get('/api/v1/qa/feedback')->status);
    }

    public function testAdminSeesTheVotes(): void
    {
        $this->createUser('admin@example.test', 'Admin', 'a-long-test-password', 'admin');
        $this->login('admin@example.test');
        $this->vote($this->app->qa->ids()[0], false);
        $res = $this->get('/admin/qa');
        self::assertSame(200, $res->status);
        self::assertStringContainsString('Q&amp;A votes', $res->body);
        self::assertStringContainsString('Not helpful', $res->body);
        self::assertContains($this->app->handle(new Request('GET', '/admin/qa', [], [], [], ['REMOTE_ADDR' => '203.0.113.99']))->status, [302, 303], 'signed-out visitors are sent to sign in');
    }
}
