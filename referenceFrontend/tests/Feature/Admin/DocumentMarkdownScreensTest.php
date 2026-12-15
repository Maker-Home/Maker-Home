<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * A document's text written in Markdown on the admin's screens (docs/design.md CNT-7, SEC-19): the
 * document's page, a version's page and the form's Preview each draw it through the one component that
 * draws every format, strong, a numbered list, a quote and a rule among it, a script typed into it as text,
 * a link to another scheme as typed, and the document's own picture from the admin's address for it.
 * Preview draws the text as Markdown, the format the server keeps a new version in, whatever format the
 * document's version stands in now.
 */
final class DocumentMarkdownScreensTest extends AdminScreenTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // A document's page reads the three lists Who can read it is chosen from, where it is drawn to choose from: empty here unless a test says.
        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([]));
        // A document's page lists its versions under its overview, read with it: none here unless a test says.
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page').'/versions', 200, A::list([]));
    }

    /** The permissions of a person who looks after documents. */
    private const array MANAGER = ['messages.document.view', 'messages.document.create', 'messages.document.delete', 'messages.document.edit', 'messages.documentVersion.create'];

    /** The version tag of the document as the API answers it. */
    private const string TAG = '"rfc7b2ede966456b3d0dbb0385a735411"';

    public function test_an_agreements_page_draws_its_text_in_markdown_through_the_one_component(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['audience' => null, 'signing' => ['requiredFor' => [], 'holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null, 'holding' => false]]));

        $page = $this->get('/admin/documents/'.A::id('page'));

        self::assertAdminPage($page);
        self::assertMarkdownDrawn((string) $page->getContent(), '/admin/documents/'.A::id('page').'/files/');
    }

    public function test_a_version_page_draws_a_text_in_markdown_through_the_one_component(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page').'/versions/2', 200, ['etag' => '"r21f852fcdfd6f22a3696313ea7de909f"', 'documentId' => A::id('page'), 'number' => 2,
            'title' => 'Sample shop rules', 'body' => self::body(), 'bodyFormat' => 'markdown', 'linkUrl' => null, 'pdf' => null, 'madeByPersonId' => A::id('writer'), 'signAgainBy' => null, 'createdAt' => A::MOMENT,
            'files' => [['id' => A::id('mapFile'), 'name' => 'map.png', 'type' => 'png', 'sizeBytes' => 900]]]);

        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 503, ['error' => ['code' => 'unavailable', 'message' => 'Later.', 'devMessage' => 'Down.', 'fields' => (object) []]]);
        $page = $this->get('/admin/documents/'.A::id('page').'/versions/2');

        self::assertAdminPage($page);
        self::assertMarkdownDrawn((string) $page->getContent(), '/admin/documents/'.A::id('page').'/versions/2/files/');
    }

    public function test_preview_of_an_edit_of_a_document_in_markdown_draws_it_as_markdown(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        $this->patch('/admin/documents/'.A::id('page'), ['title' => 'Sample shop rules', 'body' => self::body(), 'etag' => self::TAG, 'preview' => '1'])->assertRedirect('/admin/documents/'.A::id('page'));
        $page = $this->get('/admin/documents/'.A::id('page'));

        $page->assertOk();
        $html = (string) $page->getContent();
        $this->assertStringContainsString('data-testid="pagePreview"', $html);
        self::assertMarkdownDrawn($html, '/admin/documents/'.A::id('page').'/files/');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'));
    }

    public function test_preview_of_a_document_in_the_marks_draws_it_as_the_markdown_the_server_keeps(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['bodyFormat' => 'marks']));

        $this->patch('/admin/documents/'.A::id('page'), ['title' => 'Sample shop rules', 'body' => "**Bold** and *this*\nin one paragraph\n", 'etag' => self::TAG, 'preview' => '1'])->assertRedirect('/admin/documents/'.A::id('page'));
        $page = $this->get('/admin/documents/'.A::id('page'));

        $html = (string) $page->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~<p><strong>Bold</strong> and <em>this</em>\s+in one paragraph</p>~', $html, 'Markdown reads ** as strong, and a line end inside a paragraph joins it.');
    }

    /** Answer the three lists Who can read it is chosen from, which the document's page draws. */
    private function answerChoices(): void
    {
        $this->api->respond('GET', '/api/v1/plans', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/certifications', 200, A::list([]));
    }

    /**
     * Asserts that the text of {@see self::body()} is drawn as Markdown, every value escaped.
     *
     * @param  string  $html  The page.
     * @param  string  $files  The path the page's files are drawn from, before the file's id.
     */
    public static function assertMarkdownDrawn(string $html, string $files): void
    {
        self::assertStringContainsString('<h3 class="mt-3">Before you start</h3>', $html);
        self::assertStringContainsString('<p>Read <strong>all</strong> of it.</p>', $html);
        self::assertStringContainsString('<ol start="2"><li>Wear <a href="https://example.org/glasses" rel="noopener noreferrer">glasses</a></li>', $html);
        self::assertStringContainsString('<blockquote class="blockquote"><p>Fire can start in seconds.</p>', $html);
        self::assertStringContainsString('<hr>', $html);
        self::assertStringContainsString('&lt;script&gt;alert(&#039;typed&#039;)&lt;/script&gt; [this](javascript:alert(1))', $html, 'A script and a link of another scheme show as typed.');
        self::assertStringNotContainsString("<script>alert('typed')", $html);
        self::assertStringContainsString('<img class="img-fluid rounded" src="'.url($files.A::id('mapFile')).'" alt="the map">', $html);
    }

    /**
     * The text, in Markdown.
     */
    private static function body(): string
    {
        return "# Before you start\n\nRead **all** of it.\n\n2. Wear [glasses](https://example.org/glasses)\n3. Ask\n\n> Fire can start in seconds.\n\n---\n\n"
            ."<script>alert('typed')</script> [this](javascript:alert(1))\n\n![the map](file:".A::id('mapFile').")\n";
    }

    /**
     * The document as the API gives it, its version in Markdown.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function document(array $fields = []): array
    {
        return ['id' => A::id('page'), 'etag' => self::TAG, 'title' => 'Sample shop rules', 'description' => '', 'body' => self::body(), 'bodyFormat' => 'markdown', 'linkUrl' => null,
            'audience' => ['set' => 'goodStanding', 'record' => null], 'inMenu' => true, 'signing' => null, 'version' => 3, 'changedAt' => A::MOMENT, 'retiredAt' => null,
            'yours' => ['mayChange' => true, 'mayPublish' => true, 'mayRetire' => true, 'mayDeleteVersions' => true, 'inAudience' => true], 'audienceInUse' => true,
            'files' => [['id' => A::id('mapFile'), 'name' => 'map.png', 'type' => 'png', 'sizeBytes' => 1500, 'putAt' => A::MOMENT]], ...$fields];
    }
}
