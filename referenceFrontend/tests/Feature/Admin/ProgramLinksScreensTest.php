<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Programs\ProgramInput;
use App\Http\Controllers\Admin\Programs\ProgramLinksInput;
use App\Support\Kit\NoPermission;
use App\Support\Sessions\SessionLinkRows;
use Dom\HTMLDocument;
use Tests\Feature\Admin\Sessions\SessionsScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\ProgramAnswers;

/**
 * The links a program lists of its own, on its admin page (docs/design.md EVT-11): the card Links beside
 * Documents under the tab Documents and store items, drawn with the rows of a session's links, with no limit;
 * Save sends the list whole, in the order of the positions, by its own call after the program's change, only
 * where it changed; the card drawn disabled with the kit's sentence, and never sent, for a person who may not
 * change the program; and a new program's links sent once it is made.
 */
final class ProgramLinksScreensTest extends AdminScreenTestCase
{
    /** What a person who manages programs holds. */
    private const array PROGRAMS = ['events.program.view', 'events.program.create', 'events.program.delete', 'events.program.edit'];

    /** The program's tag as its change answers it. */
    private const string TAG_ONE = '"r0b1c2d3e4f5061728394a5b6c7d8e9f0"';

    /** The links the program lists. */
    private const array LINKS = [
        ['title' => 'Safety video', 'url' => 'https://video.example.org/saw', 'description' => ''],
        ['title' => 'Read before coming', 'url' => 'https://wiki.example.org/before', 'description' => ''],
    ];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('program').'/instructors', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/rosterTypes', 200, SessionsScreenTestCase::rosterTypes());
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));
    }

    public function test_the_card_links_stands_beside_documents_with_the_rows_of_a_sessions_links_and_no_limit(): void
    {
        $this->signInHolding(self::PROGRAMS);
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('program'), 200, ProgramAnswers::program('program', ['links' => self::LINKS]));

        $html = InPlace::part((string) $this->get(self::page())->assertOk()->getContent(), 'programBody');

        $this->assertMatchesRegularExpression('#id="programDocumentsAndItems".*data-testid="programDocuments".*data-testid="programLinks".*data-testid="programStoreItems"#s', $html);
        $card = (string) HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-testid="programLinks"]')?->outerHTML;
        $this->assertMatchesRegularExpression('#name="links\[0\]\[title\]" value="Safety video".*name="links\[1\]\[title\]" value="Read before coming"#s', $card);
        $this->assertStringContainsString('data-testid="classLinkEdit"', $card, 'The rows are a session\'s.');
        $this->assertStringContainsString('data-mh-order', $card);
        $this->assertStringNotContainsString('data-mh-repeater-most', $card, 'No limit on their count.');
        $this->assertStringContainsString('name="'.ProgramLinksInput::DRAWN.'" value="'.SessionLinkRows::signature(self::LINKS).'"', $card);
    }

    public function test_save_sends_the_links_whole_in_order_after_the_change_only_where_they_changed(): void
    {
        $this->signInHolding(self::PROGRAMS);
        $drawn = [ProgramLinksInput::DRAWN => SessionLinkRows::signature(self::LINKS), 'links' => [
            ['title' => 'Safety video', 'url' => 'https://video.example.org/saw', 'position' => '1'],
            ['title' => 'Read before coming', 'url' => 'https://wiki.example.org/before', 'position' => '2'],
        ]];

        $this->patch(self::page(), [...self::form(), ...$drawn])->assertSessionHas('admin.done', 'Nothing changed');
        $this->assertCount(0, $this->api->callsTo('PUT', '/api/v1/programs/'.A::id('program').'/links'), 'The links left as drawn send nothing.');

        $this->api->respond('PATCH', '/api/v1/programs/'.A::id('program'), 200, ProgramAnswers::program('program', ['etag' => self::TAG_ONE]));
        $this->api->respond('PUT', '/api/v1/programs/'.A::id('program').'/links', 200, ProgramAnswers::program('program'));
        $typed = $drawn;
        $typed['links'][0]['position'] = '2';
        $typed['links'][1]['position'] = '1';
        $typed['links'][2] = ['title' => 'Plans', 'url' => 'https://plans.example.org/box', 'position' => '3'];
        $this->patch(self::page(), [...self::form(['name' => 'Typed again']), ...$typed])->assertSessionHas('admin.done', 'Program saved');

        $sent = $this->api->callsTo('PUT', '/api/v1/programs/'.A::id('program').'/links');
        $this->assertSame(['links' => [self::LINKS[1], self::LINKS[0], ['title' => 'Plans', 'url' => 'https://plans.example.org/box', 'description' => '']]], $sent[0]['body'] ?? null, 'The list whole, in the order set.');
        $this->assertSame(self::TAG_ONE, $sent[0]['headers']['If-Match'] ?? null, 'After the change, with the tag it answered.');
    }

    public function test_the_card_is_drawn_disabled_with_the_kits_sentence_and_never_sent_for_a_person_who_may_not_change_the_program(): void
    {
        $this->signInHolding(['events.program.view']);
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('program'), 200, ProgramAnswers::program('program'));

        $html = (string) $this->get(self::page())->assertOk()->getContent();

        $group = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('fieldset[data-testid="programLinksGroup"]');
        $this->assertNotNull($group, 'The card is drawn, not left out.');
        $this->assertTrue($group->hasAttribute('disabled'));
        $this->assertStringContainsString('data-testid="programLinksNoPermission">'.NoPermission::WORDS.'</div>', $html);
        $this->assertSame(1, preg_match('/<button[^>]*value="add links"[^>]*>/', $html, $add));
        $this->assertStringContainsString('aria-describedby="programLinksNoPermission"', $add[0] ?? '');
    }

    public function test_a_new_programs_links_are_sent_once_it_is_made(): void
    {
        $this->signInHolding(self::PROGRAMS);
        $html = (string) $this->get('/admin/programs/new')->assertOk()->getContent();
        $this->assertStringContainsString('name="'.ProgramLinksInput::DRAWN.'" value="'.SessionLinkRows::signature([]).'"', $html);

        $this->api->respond('POST', '/api/v1/programs', 201, ProgramAnswers::program('made'));
        $this->api->respond('PUT', '/api/v1/programs/'.A::id('made').'/links', 200, ProgramAnswers::program('made', ['links' => [self::LINKS[0]]]));
        $this->post('/admin/programs', ['name' => 'Safety class one', 'type' => 'class', 'currency' => 'USD', 'idempotencyKey' => str_repeat('k', 20), ProgramInput::SESSION_REVIEWS => '0',
            ProgramLinksInput::DRAWN => SessionLinkRows::signature([]), 'links' => [['title' => 'Safety video', 'url' => 'https://video.example.org/saw', 'position' => '1']]])
            ->assertRedirect('http://localhost/admin/programs/'.A::id('made'));

        $sent = $this->api->callsTo('PUT', '/api/v1/programs/'.A::id('made').'/links');
        $this->assertSame(['links' => [self::LINKS[0]]], $sent[0]['body'] ?? null);
        $this->assertSame(ProgramAnswers::ETAG, $sent[0]['headers']['If-Match'] ?? null, 'With the tag the creation answered.');
    }

    /**
     * The program's page.
     */
    private static function page(): string
    {
        return '/admin/programs/'.A::id('program');
    }

    /**
     * A program's form sent with each field as it was drawn, but those typed otherwise.
     *
     * @param  array<string, mixed>  $typed  The fields typed otherwise than drawn.
     * @return array<string, mixed>
     */
    private static function form(array $typed = []): array
    {
        $drawn = ['name' => 'Safety class one', 'description' => 'Sample text.', 'lengthMinutes' => '90', 'seats' => '12'];

        return [...$drawn, 'currency' => 'USD', 'drawn' => $drawn, 'etag' => ProgramAnswers::ETAG, ...$typed];
    }
}
