<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Teaching\SetSessionLinks;
use App\Http\Controllers\Portal\Teaching\ShowSessionLinks;
use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Http\Middleware\RespondToModal;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Kit\Repeater;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;

/**
 * A class's own links on an instructor's card of the class (docs/design.md EVT-11, POR-12), with the client
 * faked: the links drawn after the program's documents under the card's head, and nothing of them where the
 * server gives none; Links in the card's foot, drawn disabled where the class answers that the person may
 * not set them, and absent on a canceled class; the form, which shows the program's documents read only and
 * lists the links with Edit, Remove, Add link and their positions, the three choices for a class of a run,
 * and Add link; Save, which sends the whole list in one call with the class's tag, in
 * the order set, and redraws the card's head and foot; each refusal at its place; and no call that reaches
 * a program's documents.
 */
final class SessionLinksTest extends PortalTestCase
{
    /** The class every test opens. */
    private const string CLASS_WORD = 'woodClass';

    /** The class's version tag, as its read gives it. */
    private const string TAG = '"r5a1e0c6a4b2d8f9e7c3b1a0d9e8f7c6b"';

    /** Now, for every test: noon of today, where the organization is. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/checkInTablets', 200, ['items' => []]);
        $this->api->fallback('GET', '/api/v1/people/'.A::id('signedIn').'/reimbursementRequests', 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('program'), 404, A::refusal('notFound', 'This was not found.'));
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/timeEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/walkInCodes', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/instructorApplications', 200, A::list([]));
    }

    /**
     * Sign an instructor in.
     */
    private function signInTeaching(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 200, ['teaching' => true] + A::currentToken($this->personId, $this->signInSessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
    }

    /**
     * The class, from tomorrow evening, as the server answers it to its instructor: a program's handout, and
     * two links of its own.
     *
     * @param  bool  $maySetLinks  Whether the instructor may set its links now.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private function taught(bool $maySetLinks = true, array $fields = []): array
    {
        return C::session(self::CLASS_WORD, 'Woodshop basics', $this->now->addDay()->setTime(18, 0), [
            'etag' => self::TAG,
            'priceFor' => 'member',
            'documents' => [self::handout()],
            'links' => [['title' => 'Slides', 'url' => 'https://slides.example.org/wood', 'description' => ''], ['title' => 'Safety video', 'url' => 'https://video.example.org/saw', 'description' => '']],
            'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => true, 'maySetLinks' => $maySetLinks, 'mayTakeAttendance' => true, 'maySubmitAttendance' => true],
            'instructors' => [['id' => A::id('signedIn'), 'etag' => '"rdca38957793b630deedc159ce6e52fed"', 'name' => 'Sample Member', 'photoUrl' => null]],
            ...$fields,
        ]);
    }

    /**
     * The program's handout, a document of its own.
     *
     * @return array<string, mixed>
     */
    private static function handout(): array
    {
        return ['id' => A::id('handout'), 'etag' => '"ra426f763c68a523455ca4e457d33e03c"', 'title' => 'Wood handout', 'description' => '', 'version' => 1, 'bodyFormat' => 'markdown', 'mustBeSigned' => false, 'linkUrl' => null];
    }

    /**
     * Script the class's card: the class, with nobody registered.
     *
     * @param  array<string, mixed>  $session  The class.
     */
    private function scriptCard(array $session): void
    {
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $session);
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/registrations', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/checkIns', 200, A::list([]));
    }

    /**
     * The address of the class's card, or of a page under it.
     *
     * @param  string  $under  The path under the card; empty for the card.
     */
    private static function card(string $under = ''): string
    {
        return 'http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).$under;
    }

    /**
     * The calls that set the class's links.
     *
     * @return list<array<string, mixed>>
     */
    private function sets(): array
    {
        return $this->api->callsTo('PUT', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/links');
    }

    /**
     * Every call that changes anything, of every operation: a program's documents among them.
     *
     * @return list<string>
     */
    private function writes(): array
    {
        $writes = [];
        foreach ($this->api->callsBesideTheOrganization() as $call) {
            if ($call['method'] !== 'GET') {
                $writes[] = $call['method'].' '.$call['path'];
            }
        }

        return $writes;
    }

    public function test_the_cards_head_names_the_programs_documents_then_the_classs_links_each_opening_in_a_new_tab(): void
    {
        $this->signInTeaching();
        $this->scriptCard($this->taught());

        $head = InPlace::part((string) $this->get(self::card())->assertOk()->getContent(), 'cardHead');

        $this->assertStringContainsString('<span data-testid="classDocuments">Documents and links: <a href="http://localhost/portal/documents/'.A::id('handout').'" data-testid="classDocumentsLink">Wood handout</a>, '
            .'<a href="https://slides.example.org/wood" target="_blank" rel="noopener noreferrer" data-testid="classDocumentsClassLink">Slides</a> <span class="text-secondary small" data-testid="externalLinkHost">slides.example.org, opens in a new tab</span>, '
            .'<a href="https://video.example.org/saw" target="_blank" rel="noopener noreferrer" data-testid="classDocumentsClassLink">Safety video</a> <span class="text-secondary small" data-testid="externalLinkHost">video.example.org, opens in a new tab</span></span>', $head);
    }

    public function test_the_cards_head_and_the_form_draw_the_programs_links_read_only_between_its_documents_and_the_classs_links(): void
    {
        $this->signInTeaching();
        $programLinks = ['programLinks' => [['title' => 'Read before coming', 'url' => 'https://wiki.example.org/before', 'description' => '']]];
        $this->scriptCard($this->taught(true, $programLinks));

        $head = InPlace::part((string) $this->get(self::card())->assertOk()->getContent(), 'cardHead');

        $this->assertMatchesRegularExpression('#data-testid="classDocumentsLink">Wood handout</a>, <a href="https://wiki.example.org/before"[^>]*data-testid="classDocumentsProgramLink">Read before coming</a>.*data-testid="classDocumentsClassLink">Slides</a>#s', $head);
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught(true, ['inRun' => false, ...$programLinks]));
        $page = $this->get(self::card('/links'))->assertOk();
        $page->assertSeeTextInOrder(['Program documents', 'Wood handout', 'Program links', ShowSessionLinks::PROGRAM_LINKS, 'Read before coming', 'Class links', 'Slides']);
        $this->assertStringNotContainsString('value="Read before coming"', (string) $page->getContent(), 'The program\'s links are not fields of the form.');
    }

    public function test_a_class_whose_links_the_server_does_not_give_draws_none(): void
    {
        $this->signInTeaching();
        $notGiven = $this->taught();
        unset($notGiven['links']);
        $this->scriptCard($notGiven);
        $html = (string) $this->get(self::card())->assertOk()->getContent();
        $this->assertStringNotContainsString('ClassLink', $html);
        $this->assertStringContainsString('data-testid="classDocuments"', $html);
    }

    public function test_a_class_with_neither_documents_nor_links_draws_no_documents(): void
    {
        $this->signInTeaching();
        $this->scriptCard($this->taught(true, ['links' => [], 'documents' => []]));
        $html = (string) $this->get(self::card())->assertOk()->getContent();
        $this->assertStringNotContainsString('data-testid="classDocuments"', $html, 'No heading where there is nothing under it.');
    }

    public function test_the_foot_offers_links_before_edit_the_program_and_opening_the_form_sends_nothing(): void
    {
        $this->signInTeaching();
        $this->scriptCard($this->taught());

        $html = (string) $this->get(self::card('/options'))->assertOk()->getContent();

        $foot = InPlace::part($html, 'cardFoot');
        $this->assertStringContainsString('href="'.self::card('/links').'" data-mh-modal data-mh-target="'.ShowTeachingCard::LINKS.'" data-testid="classLinks">Links</a>', $html);
        $this->assertLessThan(strpos($foot, 'data-testid="editProgram"'), strpos($foot, 'data-testid="classLinks"'));
        $this->assertStringContainsString('/assets/orderRows.js', (string) $this->get(self::card())->assertOk()->getContent(), 'The card loads the script the form of the links uses in the modal.');
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught());
        $this->get(self::card('/links'))->assertOk();
        $this->assertSame([], $this->writes());
    }

    public function test_where_the_class_says_the_person_may_not_set_its_links_the_press_is_drawn_disabled_and_the_form_draws_no_field(): void
    {
        $this->signInTeaching();
        $this->scriptCard($this->taught(false));

        $html = (string) $this->get(self::card('/options'))->assertOk()->getContent();

        InPlace::assertDisabledIn(InPlace::part($html, 'cardFoot'), 'classLinks');
        $this->assertStringNotContainsString('href="'.self::card('/links').'"', $html);
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught(false));
        $this->get(self::card('/links'))->assertOk()->assertSee('data-testid="classLinksNotAllowed"', false)->assertDontSee('name="links[', false);
    }

    public function test_a_canceled_class_draws_no_links_press(): void
    {
        $this->signInTeaching();
        $this->scriptCard($this->taught(false, ['cancellation' => ['canceledAt' => A::MOMENT, 'reason' => 'Snow.']]));

        $this->get(self::card())->assertOk()->assertDontSee('data-testid="classLinks"', false);
    }

    public function test_the_form_shows_the_programs_documents_read_only_then_lists_the_links_with_edit_remove_and_add_link(): void
    {
        $this->signInTeaching();
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught(true, ['inRun' => false]));

        $page = $this->get(self::card('/links'));

        self::assertPortalPage($page);
        $html = (string) $page->getContent();
        $page->assertSeeTextInOrder(['Links', 'Woodshop basics. Only the people registered see them, after the program\'s documents.', 'Program documents', ShowSessionLinks::PROGRAM_DOCUMENTS, 'Wood handout', 'Class links', 'Slides', 'Edit', 'Title', 'Web address', 'Position', 'Remove', 'Safety video', 'Remove', '+ Add link', 'Save']);
        $this->assertStringContainsString('action="'.self::card('/links').'"', $html);
        $this->assertStringContainsString('name="_method" value="PUT"', $html);
        $this->assertStringContainsString('value="'.e(self::TAG).'"', $html);
        $this->assertStringContainsString('data-mh-order', $html);
        $this->assertSame(3, substr_count($html, 'data-mh-order-row'), 'Each link is a row in order, and so is the template of an empty one.');
        $this->assertStringContainsString('<input type="text" class="form-control" id="classLinks-1-address" name="links[1][url]" value="https://video.example.org/saw"', $html, 'Web address is plain text, so the server\'s words are what the person reads.');
        $this->assertStringContainsString('name="links[1][position]" value="2"', $html);
        $this->assertStringNotContainsString('type="url"', $html);
        $this->assertStringNotContainsString('name="documentIds', $html, 'Nothing on the form names a program\'s documents.');
        $this->assertStringNotContainsString('data-testid="classLinksRange"', $html, 'A class of no run asks no choice of classes.');
    }

    public function test_a_links_description_is_drawn_under_its_title_and_in_its_field_and_a_save_sends_it(): void
    {
        $this->signInTeaching();
        $links = ['links' => [['title' => 'Prusa Slicer', 'url' => 'https://slicer.example.org/', 'description' => 'The program that prepares a model for the printer.']]];
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught(true, ['inRun' => false, ...$links]));

        $html = (string) $this->get(self::card('/links'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#>Prusa Slicer<.*<span class="text-secondary small ms-2" data-testid="classLinkDescription">The program that prepares a model for the printer.</span>#s', $html);
        $this->assertStringContainsString('name="links[0][description]" value="The program that prepares a model for the printer."', $html);
        $this->assertStringContainsString('name="links['.Repeater::PLACE.'][description]" value=""', $html, 'The blank row has the field.');

        $this->api->respond('PUT', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/links', 200, $this->taught(true, $links));
        $this->call('PUT', self::card('/links'), ['etag' => self::TAG, 'links' => [
            0 => ['title' => 'Prusa Slicer', 'description' => 'Prepares a model for the printer.', 'url' => 'https://slicer.example.org/', 'position' => '1'],
        ]], [], [], InPlace::fromModal(self::card()));

        $this->assertSame(['links' => [['title' => 'Prusa Slicer', 'url' => 'https://slicer.example.org/', 'description' => 'Prepares a model for the printer.']]], $this->sets()[0]['body']);
    }

    public function test_a_class_of_a_run_leads_with_the_three_choices_this_event_first(): void
    {
        $this->signInTeaching();
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught(true, ['inRun' => true]));

        $page = $this->get(self::card('/links'));

        $page->assertSeeTextInOrder(['Which classes', 'This session', 'This and following sessions', 'All sessions', 'Program documents', 'Class links']);
        $page->assertSee('name="range" value="thisSession" checked', false);
    }

    public function test_save_sends_the_whole_list_once_in_the_order_set_with_the_tag_and_redraws_the_head_and_the_foot(): void
    {
        $this->signInTeaching();
        $card = self::card();
        $saved = $this->taught(true, ['links' => [['title' => 'Safety video', 'url' => 'https://video.example.org/saw', 'description' => ''], ['title' => 'Wood slides', 'url' => 'https://slides.example.org/wood', 'description' => ''], ['title' => 'Glue chart', 'url' => 'https://example.org/glue', 'description' => '']]]);
        $this->api->respond('PUT', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/links', 200, $saved);

        $this->call('PUT', self::card('/links'), ['etag' => self::TAG, 'links' => [
            0 => ['title' => 'Wood slides', 'url' => 'https://slides.example.org/wood', 'position' => '2'],
            1 => ['title' => 'Safety video', 'url' => 'https://video.example.org/saw', 'position' => '1'],
            3 => ['title' => 'Glue chart', 'url' => 'https://example.org/glue', 'position' => '3'],
            4 => ['title' => '', 'url' => '', 'position' => ''],
        ]], [], [], InPlace::fromModal($card))->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $card);

        $sets = $this->sets();
        $this->assertCount(1, $sets);
        $this->assertSame(['links' => [
            ['title' => 'Safety video', 'url' => 'https://video.example.org/saw', 'description' => ''],
            ['title' => 'Wood slides', 'url' => 'https://slides.example.org/wood', 'description' => ''],
            ['title' => 'Glue chart', 'url' => 'https://example.org/glue', 'description' => ''],
        ]], $sets[0]['body'], 'Edited, the second removed and one added, in the order set, the empty row left out, and no range for a class of no run.');
        $this->assertSame(self::TAG, $sets[0]['headers']['If-Match'] ?? null);
        $this->assertSame(['PUT /api/v1/sessions/'.A::id(self::CLASS_WORD).'/links'], $this->writes(), 'Nothing else is sent: nothing of the program\'s documents.');
        $this->scriptCard($saved);
        $html = (string) $this->get($card, InPlace::read(ShowTeachingCard::LINKS))->assertOk()->getContent();
        $this->assertStringContainsString('>Glue chart</a>', InPlace::part($html, 'cardHead'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.SetSessionLinks::SAVED.'</div>', $html);
        $this->assertStringContainsString('data-testid="classLinks"', InPlace::part((string) $this->get(self::card('/options'))->assertOk()->getContent(), 'cardFoot'));
    }

    public function test_removing_every_link_sends_an_empty_list(): void
    {
        $this->signInTeaching();
        $this->api->respond('PUT', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/links', 200, $this->taught(true, ['links' => []]));

        $this->from(self::card('/links'))->put(self::card('/links'), ['etag' => self::TAG, 'links' => [0 => ['title' => '', 'url' => '', 'position' => '']]])->assertRedirect(self::card());

        $this->assertSame(['links' => []], $this->sets()[0]['body'] ?? null);
    }

    public function test_a_range_chosen_is_sent_and_this_event_sends_none(): void
    {
        $this->signInTeaching();
        $this->api->respond('PUT', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/links', 200, $this->taught());
        $this->api->respond('PUT', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/links', 200, $this->taught());
        $row = ['title' => 'Slides', 'url' => 'https://slides.example.org/wood', 'position' => '1'];

        $this->from(self::card('/links'))->put(self::card('/links'), ['etag' => self::TAG, 'range' => 'allSessions', 'links' => [$row]]);
        $this->from(self::card('/links'))->put(self::card('/links'), ['etag' => self::TAG, 'range' => 'thisSession', 'links' => [$row]]);

        $sets = $this->sets();
        $this->assertSame('allSessions', $sets[0]['body']['range'] ?? null);
        $this->assertArrayNotHasKey('range', $sets[1]['body']);
    }

    public function test_an_address_refused_is_drawn_at_its_row_in_the_servers_words_with_the_rows_in_the_order_sent(): void
    {
        $this->signInTeaching();
        $words = 'Enter a web address that starts with http:// or https://.';
        $this->api->respond('PUT', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/links', 400, A::refusal('invalidArgument', 'Some fields aren\'t valid. Check them and try again.', ['links.1.url' => $words]));

        $this->from(self::card('/links'))->put(self::card('/links'), ['etag' => self::TAG, 'links' => [
            5 => ['title' => 'Notes', 'url' => 'slides.example.org/notes', 'position' => '2'],
            7 => ['title' => 'Slides', 'url' => 'https://slides.example.org/wood', 'position' => '1'],
        ]])->assertRedirect(self::card('/links'));

        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught());
        $page = $this->get(self::card('/links'))->assertOk();
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['name="links[0][title]" value="Slides"', 'name="links[1][title]" value="Notes"', 'name="links[1][url]" value="slides.example.org/notes"', '-address-error">'.$words.'</div>'], false);
        $this->assertSame(1, preg_match_all('#<div class="invalid-feedback" id="[^"]+-address-error">#', $html));
        $this->assertStringContainsString('value="'.e(self::TAG).'"', $html, 'The form goes on carrying the tag it was sent with.');
    }

    public function test_more_than_the_server_takes_is_drawn_under_the_rows(): void
    {
        $this->signInTeaching();
        $this->api->respond('PUT', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/links', 400, A::refusal('invalidArgument', 'Some fields aren\'t valid. Check them and try again.', ['links' => 'A class can have 20 links at most.']));

        $this->from(self::card('/links'))->put(self::card('/links'), ['etag' => self::TAG, 'links' => [['title' => 'Slides', 'url' => 'https://slides.example.org/wood', 'position' => '1']]]);

        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught());
        $this->get(self::card('/links'))->assertOk()->assertSee('data-testid="classLinksFault">A class can have 20 links at most.</div>', false);
    }

    public function test_a_range_the_person_does_not_teach_all_of_is_refused_at_the_choice(): void
    {
        $this->signInTeaching();
        $words = 'You don\'t teach every class of this run. Choose This session.';
        $this->api->respond('PUT', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/links', 403, A::refusal('permissionMissing', $words));

        $this->from(self::card('/links'))->put(self::card('/links'), ['etag' => self::TAG, 'range' => 'allSessions', 'links' => [['title' => 'Slides', 'url' => 'https://slides.example.org/wood', 'position' => '1']]]);

        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught(true, ['inRun' => true]));
        $html = (string) $this->get(self::card('/links'))->assertOk()->getContent();
        $this->assertStringContainsString('id="classLinks-range-error">'.e($words).'</div>', $html);
        $this->assertStringContainsString('name="range" value="allSessions" checked', $html);
        $this->assertSame(1, substr_count($html, e($words)), 'Drawn at the choice alone, not above the form too.');
    }

    public function test_a_refusal_of_the_class_is_drawn_above_the_form_in_the_servers_words(): void
    {
        $this->signInTeaching();
        $words = 'You can\'t change the links of a class you don\'t teach.';
        $this->api->respond('PUT', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/links', 403, A::refusal('permissionMissing', $words));

        $this->from(self::card('/links'))->put(self::card('/links'), ['etag' => self::TAG, 'links' => [['title' => 'Slides', 'url' => 'https://slides.example.org/wood', 'position' => '1']]]);

        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught());
        $this->get(self::card('/links'))->assertOk()->assertSee('data-testid="refusal"', false)->assertSeeText($words)->assertSee('value="Slides"', false);
    }

    public function test_add_link_with_script_off_sends_nothing_and_draws_the_form_with_one_row_more(): void
    {
        $this->signInTeaching();

        $this->from(self::card('/links'))->put(self::card('/links'), ['etag' => self::TAG, 'mhRepeater' => 'add links', 'links' => [0 => ['title' => 'Slides', 'url' => 'https://slides.example.org/wood', 'position' => '1']]])
            ->assertRedirect(self::card('/links'));

        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught());
        $html = (string) $this->get(self::card('/links'))->assertOk()->getContent();
        $this->assertSame([], $this->sets());
        $this->assertStringContainsString('name="links[0][title]" value="Slides"', $html);
        $this->assertStringContainsString('name="links[1][title]" value=""', $html);
        $this->assertStringNotContainsString('Safety video', $html, 'Drawn from what was sent, not from the class.');
    }
}
