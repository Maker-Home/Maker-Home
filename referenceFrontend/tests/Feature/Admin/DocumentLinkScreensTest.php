<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Documents\DocumentForm;
use App\Http\Controllers\Admin\Documents\ShowDocument;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * A document that is a link on the admin's document screens (docs/design.md CNT-7), with the client faked:
 * the new document's Type, Text, PDF drawn disabled and Link, which asks a web address in place of the
 * text and sends it alone; the server's refusal of the address drawn at its field; the link's page, its
 * whole address and Open link, with no files, no signing and no Add file; its Edit, a title and a web
 * address that publish its next version; a text document's Edit, which offers no Link; the badge Link on
 * the list; and a version of a link.
 */
final class DocumentLinkScreensTest extends AdminScreenTestCase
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
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('laserVideo').'/versions', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('rules').'/versions', 200, A::list([]));
    }

    /** The permissions of a person who looks after documents. */
    private const array MANAGER = ['messages.document.view', 'messages.document.create', 'messages.document.delete', 'messages.document.edit', 'messages.documentVersion.create'];

    /** The version tag of the link as the API answers it. */
    private const string TAG = '"r3a1b2c3d4e5f60718293a4b5c6d7e8f9"';

    /** The address the link sends a person to. */
    private const string URL = 'https://video.example.org/laser-basics';

    /**
     * The laser's video, a document that is a link, as the API gives it.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function link(array $fields = []): array
    {
        return ['id' => A::id('laserVideo'), 'etag' => self::TAG, 'title' => 'Laser basics video', 'body' => '', 'bodyFormat' => 'link', 'pdf' => null,
            'audience' => ['set' => 'goodStanding', 'record' => null], 'inMenu' => true, 'signing' => null, 'version' => 2, 'changedAt' => A::MOMENT, 'retiredAt' => null,
            'linkAddress' => self::URL, 'yours' => ['mayChange' => true, 'mayPublish' => true, 'mayRetire' => true, 'mayDeleteVersions' => true], 'audienceInUse' => true, 'files' => [], ...$fields];
    }

    /** The link's page. */
    private static function page(): string
    {
        return '/admin/documents/'.A::id('laserVideo');
    }

    /** Answer the three lists the audience choice is made from. */
    private function answerChoices(): void
    {
        $this->api->respond('GET', '/api/v1/plans', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/certifications', 200, A::list([]));
    }

    public function test_the_create_form_offers_text_pdf_drawn_disabled_and_link_which_asks_the_web_address(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();

        $form = $this->get('/admin/documents/new');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Type', 'Text', 'PDF', 'Link', DocumentForm::PDF_ONLY_AGREEMENT, 'Title', 'Web address', 'It starts with http:// or https://, and opens in a new tab.', 'Text', 'Preview', 'Who can read it', 'Show it in the menu']);
        $html = (string) $form->getContent();
        $this->assertMatchesRegularExpression('/name="bodyType" value="text" checked/', $html);
        $this->assertMatchesRegularExpression('/name="bodyType" value="pdf"\s+disabled/', $html);
        $this->assertMatchesRegularExpression('/name="bodyType" value="link"\s+data-testid="bodyType-link"/', $html, 'Link is offered, and not chosen to start.');
        $this->assertMatchesRegularExpression('/<div\s+data-testid="linkAddressField"\s+data-mh-shown-when="bodyType:link" hidden>/', $html, 'The web address is shown while Link is chosen, and drawn hidden while Text is.');
        $this->assertStringContainsString('name="linkAddress"', $html);
    }

    public function test_creating_a_link_sends_its_title_and_web_address_in_place_of_the_text_and_goes_to_its_page(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('POST', '/api/v1/documents', 201, self::link(['version' => 1]));

        $sent = $this->post('/admin/documents', ['bodyType' => 'link', 'title' => 'Laser basics video', 'linkAddress' => self::URL, 'body' => 'Typed before Link was chosen.',
            'audience' => 'goodStanding', 'inMenu' => '1', 'idempotencyKey' => str_repeat('k', 32)]);

        $sent->assertRedirect(self::page());
        $call = $this->api->callsTo('POST', '/api/v1/documents')[0];
        $this->assertSame(['title' => 'Laser basics video', 'audience' => ['set' => 'goodStanding'], 'linkAddress' => self::URL, 'inMenu' => true], $call['body']);
        $this->assertSame(str_repeat('k', 32), $call['headers']['Idempotency-Key']);
    }

    public function test_an_address_the_server_refuses_is_drawn_at_its_field_in_its_words_with_link_still_chosen(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $this->api->respond('POST', '/api/v1/documents', 400, A::refusal('invalidArgument', 'Enter a web address that starts with http:// or https://.', ['linkAddress' => 'Enter a web address that starts with http:// or https://.']));

        $this->assertBackWithRefusal($this->post('/admin/documents', ['bodyType' => 'link', 'title' => 'Laser basics video', 'linkAddress' => 'video.example.org', 'audience' => 'goodStanding', 'inMenu' => '1', 'idempotencyKey' => str_repeat('k', 32)]),
            '/admin/documents/new', 'Enter a web address that starts with http:// or https://.', 'document-linkAddress');
        $this->post('/admin/documents', ['bodyType' => 'link', 'title' => 'Laser basics video', 'linkAddress' => 'video.example.org', 'audience' => 'goodStanding', 'inMenu' => '1', 'idempotencyKey' => str_repeat('k', 32)]);
        $html = (string) $this->get('/admin/documents/new')->getContent();
        $this->assertMatchesRegularExpression('/name="bodyType" value="link" checked/', $html);
        $this->assertStringContainsString('value="video.example.org"', $html);
    }

    public function test_a_links_page_draws_its_whole_address_and_open_link_and_no_files_signing_or_add_file(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('laserVideo'), 200, self::link());

        $page = $this->get(self::page());

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $text = InPlace::part($html, ShowDocument::FORM_PART);
        $this->assertStringContainsString('>Link</h3>', $text);
        $this->assertMatchesRegularExpression('#name="linkAddress" value="'.preg_quote(self::URL, '#').'"#', $text, 'The web address is a field of the page.');
        $this->assertStringContainsString('<a class="btn btn-primary" href="'.self::URL.'" target="_blank" rel="noopener noreferrer" data-testid="openLink">Open link</a>', $text);
        $this->assertStringContainsString('video.example.org, opens in a new tab', $text);
        $this->assertMatchesRegularExpression('#Version 2, saved <time#', InPlace::part($html, 'documentVersionLine'));
        foreach (['pageFiles', 'documentSigning', 'addFile', 'documentBody'] as $testid) {
            $page->assertDontSee('data-testid="'.$testid.'"', false);
        }
        $this->assertSame('<div id="documentFiles" data-mh-part=""></div>', InPlace::part($html, 'documentFiles'), 'A link\'s files part is drawn empty.');
        $page->assertDontSee('stacks-editor', false);
        $this->assertSame(1, substr_count($html, 'href="'.self::URL.'"'), 'Nothing but Open link holds the address.');
    }

    public function test_a_person_who_may_not_change_the_link_is_shown_edit_disabled(): void
    {
        $this->signInHolding(['messages.document.view']);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('laserVideo'), 200, self::link(['yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false]]));

        $page = $this->get(self::page());

        $page->assertSee('<fieldset class="mb-0" disabled data-testid="textGroup">', false);
        self::assertControlDisabled($page, 'save');
        $page->assertSee('data-testid="openLink"', false);
    }

    public function test_a_links_edit_asks_its_title_its_web_address_who_can_read_it_and_the_menu_and_publishes_them_as_its_next_version(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $this->api->respond('GET', '/api/v1/documents/'.A::id('laserVideo'), 200, self::link());
        $this->api->respond('POST', '/api/v1/documents/'.A::id('laserVideo').'/versions', 201, self::link(['version' => 3, 'linkAddress' => 'https://video.example.org/laser-basics-2']));

        $form = $this->get(self::page());

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Laser basics video', 'Save', 'Title', 'Web address', 'Who can read it', 'Show it in the menu']);
        $form->assertSee('value="'.self::URL.'"', false)->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
        $form->assertSee('name="audience" value="goodStanding" required checked', false);
        foreach (['name="bodyType"', 'name="body"', 'data-testid="preview"', 'name="pdf"', 'documentEditor.js', 'stacks-editor'] as $absent) {
            $form->assertDontSee($absent, false);
        }

        $sent = $this->patch(self::page(), ['title' => 'Laser basics video', 'linkAddress' => 'https://video.example.org/laser-basics-2', 'bodyType' => 'pdf', 'audience' => 'goodStanding', 'inMenu' => '1',
            'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32)]);

        $sent->assertRedirect(self::page());
        $call = $this->api->callsTo('POST', '/api/v1/documents/'.A::id('laserVideo').'/versions')[0];
        $this->assertSame(['title' => 'Laser basics video', 'linkAddress' => 'https://video.example.org/laser-basics-2'], $call['body'], 'A link stays a link: a Type sent is not read.');
        $this->assertSame(self::TAG, $call['headers']['If-Match'] ?? null);
        $this->assertSame(str_repeat('k', 32), $call['headers']['Idempotency-Key'] ?? null);
        $this->assertSame('Document saved', session('admin.done'));
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('laserVideo')), 'Who can read it and the menu, left as they were, are not sent.');
    }

    public function test_a_links_edit_with_nothing_changed_sends_nothing(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('laserVideo'), 200, self::link());

        $this->patch(self::page(), ['title' => 'Laser basics video', 'linkAddress' => self::URL, 'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32)])->assertRedirect(self::page());

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('laserVideo').'/versions'));
        $this->assertSame('Nothing changed', session('admin.done'));
    }

    public function test_a_text_documents_edit_offers_no_link_and_sends_its_text_as_before(): void
    {
        $this->signInHolding(self::MANAGER);
        $text = self::link(['id' => A::id('rules'), 'title' => 'Sample shop rules', 'body' => "Read it.\n", 'bodyFormat' => 'markdown', 'linkAddress' => null]);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('rules'), 200, $text);
        $this->api->respond('POST', '/api/v1/documents/'.A::id('rules').'/versions', 201, ['version' => 3] + $text);

        $this->answerChoices();
        $form = $this->get('/admin/documents/'.A::id('rules'));

        $form->assertSeeInOrder(['Save', 'Type', 'Text', 'PDF', 'Title', 'Text', 'Preview'])->assertDontSee('data-testid="bodyType-link"', false)->assertDontSee('name="linkAddress"', false);
        $this->patch('/admin/documents/'.A::id('rules'), ['bodyType' => 'link', 'title' => 'Sample shop rules', 'body' => 'Read it twice.', 'linkAddress' => self::URL, 'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32)]);
        $this->assertSame(['title' => 'Sample shop rules', 'body' => 'Read it twice.'], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('rules').'/versions')[0]['body'], 'Link sent for a text is not one.');
    }

    public function test_the_list_marks_a_link_and_its_title_leads_to_its_page_here(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([self::link()]));

        $page = $this->get('/admin/documents');

        self::assertAdminPage($page);
        $page->assertSee('<a href="'.url(self::page()).'?from='.urlencode('/admin/documents').'">Laser basics video</a> <span class="badge bg-secondary-lt" data-testid="pageIsLink">Link</span>', false);
        $page->assertDontSee('href="'.self::URL.'"', false);
    }

    public function test_a_version_of_a_link_draws_its_address_and_open_link_in_place_of_its_text_and_files(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('laserVideo').'/versions/1', 200, ['etag' => '"r6e1d2f3a4b5c6d7e8f9a0b1c2d3e4f5a"', 'documentId' => A::id('laserVideo'), 'number' => 1, 'title' => 'Laser basics video',
            'body' => '', 'bodyFormat' => 'link', 'linkAddress' => 'https://video.example.org/old', 'pdf' => null, 'files' => [], 'madeByPersonId' => A::id('writer'), 'signAgainBy' => null, 'createdAt' => A::MOMENT]);

        $this->api->respond('GET', '/api/v1/documents/'.A::id('laserVideo'), 503, ['error' => ['code' => 'unavailable', 'message' => 'Later.', 'devMessage' => 'Down.', 'fields' => (object) []]]);
        $page = $this->get(self::page().'/versions/1');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Laser basics video, version 1', 'Link', 'https://video.example.org/old', 'Open link']);
        $page->assertSee('href="https://video.example.org/old" target="_blank" rel="noopener noreferrer" data-testid="openLink"', false);
        $page->assertDontSee('data-testid="versionFiles"', false)->assertDontSee('data-testid="versionBody"', false);
    }
}
