<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * The documents for members (docs/design.md POR-15, CNT-7, SEC-19), with the client faked: the list of
 * those in the menu that the person is in the audience of, from one call, in the member's menu as Documents and links; one
 * document with its text drawn from the server's marks, a script typed into it shown as text, and its
 * files; a document for others refused in the server's words; and a file given as an attachment that is
 * never shown as a page; a document that is a link listed as one, opening its address in a new tab, and its
 * own page with the whole address and Open link in place of a text and files.
 */
final class MemberDocumentsTest extends PortalTestCase
{
    /** The person took no class. */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([]));
    }

    /**
     * A document as it stands.
     *
     * @param  string  $body  Its text.
     * @return array<string, mixed>
     */
    private static function document(string $body): array
    {
        return ['id' => A::id('page'), 'etag' => '"r437ba922af4f0859c3e005b1dc7ab8db"', 'title' => 'Sample shop rules', 'description' => '', 'body' => $body, 'audience' => ['set' => 'goodStanding', 'record' => null], 'inMenu' => true, 'signing' => null,
            'version' => 2, 'bodyFormat' => 'markdown', 'changedAt' => A::MOMENT, 'retiredAt' => null, 'linkUrl' => null, 'yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false, 'inAudience' => true],
            'files' => [['id' => A::id('rulesFile'), 'name' => 'rules.pdf', 'type' => 'pdf', 'sizeBytes' => 1200, 'putAt' => A::MOMENT],
                ['id' => A::id('mapFile'), 'name' => 'map.png', 'type' => 'png', 'sizeBytes' => 900, 'putAt' => A::MOMENT]]];
    }

    public function test_the_list_shows_the_documents_in_the_menu_the_person_may_read_from_one_call(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([['id' => A::id('page'), 'etag' => '"r437ba922af4f0859c3e005b1dc7ab8db"', 'title' => 'Sample shop rules', 'description' => '', 'audience' => null, 'inMenu' => true, 'signing' => null, 'version' => 1,
            'bodyFormat' => 'markdown', 'changedAt' => A::MOMENT, 'retiredAt' => null, 'linkUrl' => null, 'yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false, 'inAudience' => true]]]));

        $page = $this->get('/portal/documents');

        self::assertPortalPage($page);
        $this->assertStringContainsString('<span class="nav-link-title">Documents and links</span>', self::barOf($page), 'The menu offers the documents.');
        $page->assertSeeInOrder(['Documents and links', 'The whole organization', 'Sample shop rules']);
        $page->assertSeeText('Sample shop rules')->assertSee('href="'.url('/portal/documents/'.A::id('page')).'"', false);
        $this->assertSame([['inMenu' => 'true', 'limit' => '200']], array_column($this->api->callsTo('GET', '/api/v1/documents'), 'query'), 'Only the documents in the menu are listed.');
    }

    public function test_with_no_document_for_them_the_list_says_so(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([]));

        $this->get('/portal/documents')->assertOk()->assertSeeText('No document yet.');
    }

    public function test_a_document_draws_its_marks_as_markup_of_its_own_and_a_script_in_it_as_text(): void
    {
        $this->signInAsMember();
        $body = "# Before you start\nRead *all* of this. <script>alert('typed')</script>\n- Wear [glasses](https://example.org/glasses)\n"
            ."- Never [this](javascript:alert(1))\nThe [rules](file:".A::id('rulesFile').') and ![the map](file:'.A::id('mapFile').")\n";
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document($body));

        $page = $this->get('/portal/documents/'.A::id('page'));

        self::assertPortalPage($page);
        $html = (string) $page->getContent();
        $this->assertStringContainsString('<h2 class="mt-3">Before you start', $html);
        $this->assertStringContainsString('<em>all</em>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(&#039;typed&#039;)&lt;/script&gt;', $html, 'A script typed into a document shows as text.');
        $this->assertStringNotContainsString("<script>alert('typed')", $html);
        $this->assertStringContainsString('<a href="https://example.org/glasses" rel="noopener noreferrer">glasses</a>', $html);
        $this->assertStringContainsString('[this](javascript:alert(1))', $html, 'An address of another sort is no link, and shows as typed.');
        $this->assertStringContainsString('href="'.url('/portal/documents/'.A::id('page').'/files/'.A::id('rulesFile')).'" download>rules</a>', $html);
        $this->assertStringContainsString('<img class="img-fluid rounded" src="'.url('/portal/documents/'.A::id('page').'/files/'.A::id('mapFile')).'" alt="the map">', $html);
        $this->assertSame(2, substr_count($html, 'data-testid="pageFile"'), 'Each of its files is offered to save.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/documents/'.A::id('page')));
    }

    public function test_a_document_in_markdown_is_drawn_by_its_format_through_the_one_component(): void
    {
        $this->signInAsMember();
        $body = "# Before you start\n\nRead **all** of it.\n\n2. Wear [glasses](https://example.org/glasses)\n3. Ask\n\n> Fire can start in seconds.\n\n---\n\n"
            ."<script>alert('typed')</script> [this](javascript:alert(1))\n\n![the map](file:".A::id('mapFile').")\n";
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, ['etag' => '"r02a1af81bbaeee927bbf17ba46163165"', 'bodyFormat' => 'markdown', ...self::document($body)]);

        $page = $this->get('/portal/documents/'.A::id('page'));

        self::assertPortalPage($page);
        $html = (string) $page->getContent();
        $this->assertStringContainsString('<h2 class="mt-3">Before you start</h2>', $html, 'A heading of the text is a level under the document\'s title.');
        $this->assertStringContainsString('<p>Read <strong>all</strong> of it.</p>', $html);
        $this->assertStringContainsString('<ol start="2"><li>Wear <a href="https://example.org/glasses" rel="noopener noreferrer">glasses</a></li>', $html);
        $this->assertStringContainsString('<blockquote class="blockquote"><p>Fire can start in seconds.</p>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(&#039;typed&#039;)&lt;/script&gt; [this](javascript:alert(1))', $html, 'A script and a link of another scheme show as typed.');
        $this->assertStringNotContainsString("<script>alert('typed')", $html);
        $this->assertStringContainsString('<img class="img-fluid rounded" src="'.url('/portal/documents/'.A::id('page').'/files/'.A::id('mapFile')).'" alt="the map">', $html);
    }

    public function test_a_link_is_listed_as_a_link_that_opens_its_address_in_a_new_tab(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([
            ['id' => A::id('page'), 'etag' => '"r437ba922af4f0859c3e005b1dc7ab8db"', 'title' => 'Sample shop rules', 'description' => '', 'audience' => null, 'inMenu' => true, 'signing' => null, 'version' => 1,
                'bodyFormat' => 'markdown', 'changedAt' => A::MOMENT, 'retiredAt' => null, 'linkUrl' => null, 'yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false, 'inAudience' => true]],
            ['id' => A::id('supplier'), 'etag' => '"r5f2a8c1d3e4b6a7980c1d2e3f4a5b6c7"', 'title' => 'Wood supplier', 'description' => '', 'audience' => null, 'inMenu' => true, 'signing' => null, 'version' => 1,
                'bodyFormat' => 'link', 'changedAt' => A::MOMENT, 'retiredAt' => null, 'linkUrl' => 'https://wood.example.org/catalog', 'yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false, 'inAudience' => true]],
        ]));

        $html = (string) $this->get('/portal/documents')->assertOk()->getContent();

        $this->assertStringContainsString('<a href="'.url('/portal/documents/'.A::id('page')).'" data-testid="groupItemsLink">Sample shop rules</a>', $html);
        $this->assertStringContainsString('<a href="https://wood.example.org/catalog" target="_blank" rel="noopener noreferrer" data-testid="groupItemsLink">Wood supplier</a> <span class="text-secondary small" data-testid="externalLinkHost">wood.example.org, opens in a new tab</span>', $html);
        $this->assertStringNotContainsString('/portal/documents/'.A::id('supplier'), $html, 'A link leads to its address, not to a page of its own.');
    }

    public function test_a_document_given_as_a_pdf_is_listed_as_its_file_to_download(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([
            ['id' => A::id('rules'), 'etag' => '"r437ba922af4f0859c3e005b1dc7ab8db"', 'title' => 'Shop rules', 'description' => '', 'audience' => null, 'inMenu' => true, 'signing' => null, 'version' => 2,
                'bodyFormat' => 'pdf', 'changedAt' => A::MOMENT, 'retiredAt' => null, 'linkUrl' => null, 'yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false, 'inAudience' => true]],
        ]));

        $html = (string) $this->get('/portal/documents')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<a href="/documents/'.A::id('rules').'/versions/2/pdf" data-testid="groupItemsLink" download(="")?><svg[^>]*>.*?</svg>\s+Shop rules</a> <span class="text-secondary small" data-testid="downloadType">PDF</span>#s', $html);
        $this->assertStringNotContainsString('/portal/documents/'.A::id('rules'), $html, 'A PDF leads to its file, not to a page with no text.');
    }

    public function test_a_links_own_page_draws_its_whole_address_and_open_link_in_place_of_a_text_and_files(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/documents/'.A::id('supplier'), 200, ['id' => A::id('supplier'), 'etag' => '"r5f2a8c1d3e4b6a7980c1d2e3f4a5b6c7"', 'title' => 'Wood supplier', 'description' => '', 'body' => '', 'bodyFormat' => 'link',
            'audience' => null, 'inMenu' => true, 'signing' => null, 'version' => 1, 'changedAt' => A::MOMENT, 'retiredAt' => null, 'linkUrl' => 'https://wood.example.org/catalog', 'yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false, 'inAudience' => true], 'files' => []]);

        $page = $this->get('/portal/documents/'.A::id('supplier'));

        self::assertPortalPage($page);
        $page->assertSeeInOrder(['Wood supplier', 'Link', 'https://wood.example.org/catalog', 'Open link', 'wood.example.org, opens in a new tab']);
        $page->assertSee('<a class="btn btn-primary" href="https://wood.example.org/catalog" target="_blank" rel="noopener noreferrer" data-testid="openLink">Open link</a>', false);
        $page->assertDontSee('data-testid="pageBody"', false)->assertDontSee('data-testid="pageFiles"', false);
    }

    public function test_a_document_for_others_is_refused_in_the_servers_words(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 403, A::refusal('audienceExcludes', 'This document is for members in good standing.'));

        $this->get('/portal/documents/'.A::id('page'))->assertSeeText('This document is for members in good standing.')->assertDontSee('data-testid="pageBody"', false);
    }

    public function test_a_file_is_given_as_an_attachment_and_never_as_a_page(): void
    {
        $this->signInAsMember();
        $this->api->respondWithFile('GET', '/api/v1/documents/'.A::id('page').'/files/'.A::id('rulesFile'), '<html><script>alert(1)</script></html>', 'text/html', 'rules.html');

        $file = $this->get('/portal/documents/'.A::id('page').'/files/'.A::id('rulesFile'));

        $file->assertOk()->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('Content-Disposition', 'attachment; filename="rules.html"');
        $file->assertHeader('Cache-Control', 'no-cache, private');
    }

    public function test_a_picture_keeps_its_type_so_the_document_can_draw_it(): void
    {
        $this->signInAsMember();
        $this->api->respondWithFile('GET', '/api/v1/documents/'.A::id('page').'/files/'.A::id('mapFile'), "\x89PNG\r\n\x1a\nmap", 'image/png', 'map.png');

        $this->get('/portal/documents/'.A::id('page').'/files/'.A::id('mapFile'))->assertOk()->assertHeader('Content-Type', 'image/png');
    }
}
