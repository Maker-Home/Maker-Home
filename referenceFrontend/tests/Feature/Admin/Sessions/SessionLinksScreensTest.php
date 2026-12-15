<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Sessions\SessionLinksInput;
use App\Support\Admin\SeveralCallSave;
use App\Support\Kit\NoPermission;
use Dom\HTMLDocument;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * A session's own links on its admin page (docs/design.md EVT-11): listed in the summary after its program's
 * documents, each opening in a new tab, with no press of their own; the group Links of the session's one
 * Edit, after Access and Instructor pay, drawn with the rows of the instructor's Links, sent whole by its
 * own call only where the list changed, after the facts and before the pay, with the tag the call before
 * answered and the range chosen; a group posted missing never sent; the group disabled and never sent where
 * the session's answer says the person may not set them; each refusal at its place, a later one after an
 * earlier call saved, and a second press after a refusal with nothing saved.
 */
final class SessionLinksScreensTest extends SessionsScreenTestCase
{
    /** The session's page. */
    private const string PAGE = 'http://localhost/admin/sessions/'.self::EVENT;

    /** The session's Edit. */
    private const string EDIT = self::PAGE;

    /** The API's path of the session. */
    private const string API = '/api/v1/sessions/'.self::EVENT;

    /** The API's path of the session's links. */
    private const string LINKS = self::API.'/links';

    /** The session's tag as the first call of a save answers it. */
    private const string TAG_ONE = '"r0b1c2d3e4f5061728394a5b6c7d8e9f0"';

    /** The session's tag as the second call of a save answers it. */
    private const string TAG_TWO = '"r9e8d7c6b5a49382716051f2e3d4c5b6a"';

    /** The words of a refused address, as the server gives them. */
    private const string URL_WORDS = 'Enter a web address that starts with http:// or https://.';

    public function test_the_section_links_lists_the_programs_documents_read_only_over_the_events_own_links_as_rows(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptPage(self::withLinks(['documents' => [self::handout()]]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $documents = (string) HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-testid="eventDocuments"]')?->outerHTML;
        $this->assertStringContainsString('Wood handout', $documents, 'The program\'s documents, read only.');
        $this->assertStringNotContainsString('<input', $documents);
        $this->assertMatchesRegularExpression('#data-testid="eventDocuments".*data-testid="eventLinksGroup".*value="Slides".*value="Safety video"#s', $html, 'Then the session\'s own links, as rows, in their order.');
    }

    public function test_the_section_links_draws_the_programs_links_read_only_between_its_documents_and_the_rows_saying_where_they_are_set(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionEdit);
        $this->scriptPage(self::withLinks(['documents' => [self::handout()], 'programLinks' => [['title' => 'Read before coming', 'url' => 'https://wiki.example.org/before', 'description' => '']]]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="eventDocuments".*Wood handout.*data-testid="eventDocumentListProgramLink">Read before coming</a>.*data-testid="eventProgramLinksSetOn">Its links are set on <a href="[^"]*/admin/programs/[^"]+"[^>]*>the program</a>.*data-testid="eventLinksGroup".*value="Slides"#s', $html);
        $this->assertStringNotContainsString('value="Read before coming"', $html, 'Read only.');
    }

    public function test_a_session_of_an_event_program_draws_its_rows_under_its_programs_documents(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptPage(self::withLinks([], true, ['type' => 'event', 'program' => ['id' => 'EventProgramEventProgr01', 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening'], 'title' => 'Open evening']));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringContainsString('value="Safety video"', $html);
        $this->assertMatchesRegularExpression('#data-testid="eventDocuments">\s*<span class="form-label d-block">From its program</span>\s*<p class="text-secondary mb-0">None.</p>#', $html, 'Every session has a program, whose documents it carries: none here.');
    }

    public function test_save_is_open_for_a_person_the_event_says_may_set_its_links_alone_and_the_rest_is_closed(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptPage(self::withLinks());
        $this->api->respond('GET', self::API, 200, self::withLinks([], false));

        $open = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<button[^>]*data-mh-record-save[^>]*data-testid="save"#', $open, 'Save can be pressed.');
        $this->assertStringContainsString('<fieldset class="mb-3"  data-testid="eventLinksGroup">', $open);
        $this->assertStringContainsString('<fieldset disabled data-testid="eventOwnFields">', $open);

        $closed = $this->get(self::PAGE)->assertOk();
        self::assertControlDisabled($closed, 'save');
        $closed->assertSee('data-testid="eventLinksNoPermission"', false);
    }

    public function test_edit_draws_the_group_after_access_and_the_pay_with_the_instructors_rows(): void
    {
        $this->managingThePay();
        $this->api->fallback('GET', self::API, 200, self::withLinks(['payArrangement' => self::pay()]));

        $page = $this->get(self::EDIT)->assertOk();

        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['data-testid="eventEditAccess"', 'data-testid="eventEditPay"', 'data-testid="eventLinksGroup"', '<legend class="form-label">Links</legend>', 'data-testid="listingChoices"'], false);
        $group = self::between($html, 'data-testid="eventLinksGroup"', '</fieldset>');
        $this->assertStringNotContainsString(' disabled', substr($group, 0, 40));
        $page->assertSeeInOrder(['name="links[0][title]" value="Slides"', 'name="links[0][url]" value="https://slides.example.org/wood"', 'name="links[1][title]" value="Safety video"'], false);
        $this->assertMatchesRegularExpression('#<input type="text"[^>]*name="links\[0\]\[url\]"#', $html, 'The web address is plain text, so the server\'s words are what the person reads.');
        $this->assertStringContainsString('data-testid="classLinkEdit"', $group, 'The rows are the instructor\'s.');
        $this->assertStringNotContainsString('data-mh-repeater-most', $group, 'No limit on the count.');
        $this->assertStringContainsString('data-mh-order', $group);
        $this->assertStringContainsString('+ Add link', $group);
        $this->assertStringContainsString('/assets/orderRows.js', $html);
        $this->assertStringContainsString('name="'.SessionLinksInput::DRAWN.'" value="', $group);
    }

    public function test_save_sends_the_links_only_where_they_changed_after_the_facts_and_before_the_pay_each_with_the_tag_the_call_before_answered(): void
    {
        $this->managingThePay();
        $this->api->fallback('GET', self::API, 200, self::withLinks(['payArrangement' => self::pay()]));
        $form = self::editAsDrawn((string) $this->get(self::EDIT)->assertOk()->getContent());

        $this->patch(self::PAGE, $form)->assertSessionHas('admin.done', 'Nothing changed');
        $this->assertSame([], $this->changes(), 'The links left as drawn send nothing.');

        $this->api->respond('PATCH', self::API, 200, self::withLinks(['etag' => self::TAG_ONE]));
        $this->api->respond('PUT', self::LINKS, 200, self::withLinks(['etag' => self::TAG_TWO]));
        $this->api->respond('PUT', self::API.'/payArrangement', 200, self::pay());
        $form['note'] = 'Bring gloves.';
        $form['links'][0]['position'] = '2';
        $form['links'][1]['position'] = '1';
        $form['links'][2] = ['title' => 'Plans', 'url' => 'https://plans.example.org/box', 'position' => '3'];
        $form['pay']['flatAmount'] = '60';

        $this->patch(self::PAGE, $form)->assertRedirect(self::PAGE)->assertSessionHas('admin.done', 'Session saved');

        $this->assertSame(['PATCH '.self::API, 'PUT '.self::LINKS, 'PUT '.self::API.'/payArrangement'], $this->changes());
        $this->assertSame([self::EVENT_TAG, self::TAG_ONE, self::TAG_TWO], $this->tags(), 'Each call goes with the tag the one before answered.');
        $this->assertSame(['links' => [
            ['title' => 'Safety video', 'url' => 'https://video.example.org/saw', 'description' => ''],
            ['title' => 'Slides', 'url' => 'https://slides.example.org/wood', 'description' => ''],
            ['title' => 'Plans', 'url' => 'https://plans.example.org/box', 'description' => ''],
        ]], $this->api->callsTo('PUT', self::LINKS)[0]['body'], 'The list is sent whole, in the order set, with no range for a session of no run.');
        $this->assertSame(['note' => 'Bring gloves.'], $this->api->callsTo('PATCH', self::API)[0]['body'], 'The facts\' call carries nothing of the links.');
    }

    public function test_for_an_event_of_a_run_the_links_follow_the_range_chosen(): void
    {
        $this->managing();
        $session = self::withLinks(['firstOfRunId' => A::id('first'), 'ranges' => ['thisSession' => ['sessions' => 1, 'people' => 0], 'thisAndFollowing' => ['sessions' => 3, 'people' => 0], 'allSessions' => ['sessions' => 4, 'people' => 0]]]);
        $this->api->fallback('GET', self::API, 200, $session);
        $this->api->fallback('PUT', self::LINKS, 200, $session);
        $form = self::editAsDrawn((string) $this->get(self::EDIT)->assertOk()->getContent());
        $form['links'][1]['url'] = 'https://video.example.org/saw-two';

        $this->patch(self::PAGE, [...$form, 'range' => 'allSessions'])->assertSessionHas('admin.done', 'Session saved');
        $this->patch(self::PAGE, [...$form, 'range' => 'thisSession'])->assertSessionHas('admin.done', 'Session saved');

        $sent = array_column($this->api->callsTo('PUT', self::LINKS), 'body');
        $this->assertSame('allSessions', $sent[0]['range'] ?? null);
        $this->assertIsArray($sent[1]);
        $this->assertArrayNotHasKey('range', $sent[1], 'This session sends no range.');
        $this->assertSame(['PUT '.self::LINKS, 'PUT '.self::LINKS], $this->changes(), 'The links alone changed: nothing else is sent.');
    }

    public function test_a_group_posted_missing_is_not_sent_and_every_row_removed_sends_an_empty_list(): void
    {
        $this->managing();
        $this->api->fallback('GET', self::API, 200, self::withLinks());
        $this->api->respond('PATCH', self::API, 200, self::withLinks(['etag' => self::TAG_ONE]));
        $this->api->respond('PUT', self::LINKS, 200, self::withLinks(['etag' => self::TAG_ONE, 'links' => []]));
        $form = self::editAsDrawn((string) $this->get(self::EDIT)->assertOk()->getContent());
        $missing = $form;
        unset($missing['links'], $missing[SessionLinksInput::DRAWN]);

        $this->patch(self::PAGE, [...$missing, 'note' => 'Bring gloves.'])->assertSessionHas('admin.done', 'Session saved');
        $this->assertSame(['PATCH '.self::API], $this->changes(), 'A group not posted is not sent: it is never a list emptied.');

        $emptied = $form;
        unset($emptied['links']);
        $this->patch(self::PAGE, $emptied)->assertSessionHas('admin.done', 'Session saved');
        $this->assertSame(['PATCH '.self::API, 'PUT '.self::LINKS], $this->changes());
        $this->assertSame(['links' => []], $this->api->callsTo('PUT', self::LINKS)[0]['body']);
    }

    public function test_without_the_events_word_that_the_person_may_set_its_links_the_group_is_drawn_disabled_and_never_sent(): void
    {
        $this->managing();
        $this->api->fallback('GET', self::API, 200, self::withLinks([], false));
        $this->api->respond('PATCH', self::API, 200, self::withLinks(['etag' => self::TAG_ONE], false));

        $html = (string) $this->get(self::EDIT)->assertOk()->getContent();

        $group = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('fieldset[data-testid="eventLinksGroup"]');
        $this->assertNotNull($group, 'The group is drawn, not left out.');
        $this->assertTrue($group->hasAttribute('disabled'));
        $this->assertStringContainsString('data-testid="eventLinksNoPermission">'.NoPermission::WORDS.'</div>', $html);
        $this->assertSame(1, preg_match('/<button[^>]*value="add links"[^>]*>/', $html, $add));
        $this->assertStringContainsString('aria-describedby="eventLinksNoPermission"', $add[0] ?? '');
        $form = self::editAsDrawn($html);
        $this->assertArrayNotHasKey('links', $form);
        $this->assertArrayNotHasKey(SessionLinksInput::DRAWN, $form);

        $this->patch(self::PAGE, [...$form, 'note' => 'Bring gloves.'])->assertSessionHas('admin.done', 'Session saved');
        $this->assertSame(['PATCH '.self::API], $this->changes());

        $this->patch(self::PAGE, [...$form, SessionLinksInput::DRAWN => 'drawn', 'links' => [['title' => 'Posted anyway', 'url' => 'https://example.org/anyway', 'position' => '1']]]);
        $this->assertSame(['PATCH '.self::API], $this->changes(), 'Links posted where the session says the person may not set them are not read.');
    }

    public function test_an_address_refused_with_nothing_saved_is_drawn_at_its_row_and_a_second_press_sends_the_list_with_the_first_tag(): void
    {
        $this->managing();
        $this->api->fallback('GET', self::API, 200, self::withLinks());
        $this->api->respond('PUT', self::LINKS, 400, self::refused('invalidArgument', 'Some fields aren\'t valid. Check them and try again.', ['links.0.url' => self::URL_WORDS]));
        $this->api->respond('PUT', self::LINKS, 200, self::withLinks(['etag' => self::TAG_ONE]));
        $form = self::editAsDrawn((string) $this->get(self::EDIT)->assertOk()->getContent());
        $form['links'][1]['position'] = '1';
        $form['links'][0]['position'] = '2';
        $form['links'][1]['url'] = 'video.example.org/saw';

        $this->patch(self::PAGE, $form)->assertRedirect(self::EDIT);

        $this->assertSame(['PUT '.self::LINKS], $this->changes());
        $page = $this->get(self::EDIT)->assertOk();
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['name="links[0][title]" value="Safety video"', 'name="links[0][url]" value="video.example.org/saw"', '-address-error">'.self::URL_WORDS.'</div>', 'name="links[1][title]" value="Slides"'], false);
        $this->assertSame(1, preg_match_all('#<div class="invalid-feedback" id="[^"]+-address-error">#', $html));
        $again = self::editAsDrawn($html);
        $this->assertSame($form[SessionLinksInput::DRAWN], $again[SessionLinksInput::DRAWN], 'The list goes back with what it was first drawn with.');
        $this->assertSame(self::EVENT_TAG, $again['etag']);

        $again['links'][0]['url'] = 'https://video.example.org/saw';
        $this->patch(self::PAGE, $again)->assertSessionHas('admin.done', 'Session saved');

        $this->assertSame(['PUT '.self::LINKS, 'PUT '.self::LINKS], $this->changes());
        $this->assertSame(self::EVENT_TAG, $this->api->callsTo('PUT', self::LINKS)[1]['headers']['If-Match'] ?? null);
        $this->assertSame([['title' => 'Safety video', 'url' => 'https://video.example.org/saw', 'description' => ''], ['title' => 'Slides', 'url' => 'https://slides.example.org/wood', 'description' => '']],
            $this->api->callsTo('PUT', self::LINKS)[1]['body']['links'] ?? null);
    }

    public function test_more_links_than_the_server_takes_are_refused_under_the_rows(): void
    {
        $this->managing();
        $this->api->fallback('GET', self::API, 200, self::withLinks());
        $this->api->respond('PUT', self::LINKS, 400, self::refused('invalidArgument', 'Some fields aren\'t valid. Check them and try again.', ['links' => 'A session can have 20 links at most.']));
        $form = self::editAsDrawn((string) $this->get(self::EDIT)->assertOk()->getContent());
        $form['links'][2] = ['title' => 'Plans', 'url' => 'https://plans.example.org/box', 'position' => '3'];

        $this->patch(self::PAGE, $form)->assertRedirect(self::EDIT);

        $this->get(self::EDIT)->assertOk()->assertSee('data-testid="eventLinksFault">A session can have 20 links at most.</div>', false);
    }

    public function test_a_range_the_person_may_not_set_every_event_of_is_refused_at_the_choice(): void
    {
        $this->managing();
        $words = 'You don\'t teach every class of this run. Choose This session.';
        $session = self::withLinks(['firstOfRunId' => A::id('first'), 'ranges' => ['thisSession' => ['sessions' => 1, 'people' => 0], 'thisAndFollowing' => ['sessions' => 3, 'people' => 0], 'allSessions' => ['sessions' => 4, 'people' => 0]]]);
        $this->api->fallback('GET', self::API, 200, $session);
        $this->api->respond('PUT', self::LINKS, 403, self::refused('permissionMissing', $words));
        $form = self::editAsDrawn((string) $this->get(self::EDIT)->assertOk()->getContent());
        $form['links'][1]['title'] = 'The saw';

        $this->patch(self::PAGE, [...$form, 'range' => 'allSessions'])->assertRedirect(self::EDIT);

        $page = $this->get(self::EDIT)->assertOk();
        $page->assertSeeInOrder(['data-testid="range-allSessions"', 'name="range" value="allSessions" checked', '<div class="invalid-feedback d-block">'.e($words).'</div>', 'data-testid="eventLinksGroup"', 'value="The saw"'], false);
    }

    public function test_the_links_refused_after_the_facts_saved_keep_what_was_typed_and_a_second_press_sends_the_links_alone(): void
    {
        $this->managing();
        $this->api->respond('GET', self::API, 200, self::withLinks());
        $this->api->respond('GET', self::API, 200, self::withLinks(['etag' => self::TAG_ONE, 'note' => 'Bring gloves.']));
        $this->api->respond('PATCH', self::API, 200, self::withLinks(['etag' => self::TAG_ONE, 'note' => 'Bring gloves.']));
        $this->api->respond('PUT', self::LINKS, 400, self::refused('invalidArgument', 'Some fields aren\'t valid. Check them and try again.', ['links.1.url' => self::URL_WORDS]));
        $this->api->respond('PUT', self::LINKS, 200, self::withLinks(['etag' => self::TAG_TWO]));
        $form = self::editAsDrawn((string) $this->get(self::EDIT)->assertOk()->getContent());
        $form['note'] = 'Bring gloves.';
        $form['links'][1]['url'] = 'video.example.org';

        $this->patch(self::PAGE, $form)->assertRedirect(self::EDIT);

        $this->assertSame(['PATCH '.self::API, 'PUT '.self::LINKS], $this->changes());
        $this->assertSame(self::TAG_ONE, $this->api->callsTo('PUT', self::LINKS)[0]['headers']['If-Match'] ?? null);
        $page = $this->get(self::EDIT)->assertOk();
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['data-testid="othersSaved">'.SeveralCallSave::OTHERS_SAVED.'</div>', 'name="links[1][url]" value="video.example.org"', '-address-error">'.self::URL_WORDS.'</div>'], false);
        $this->assertStringContainsString('name="etag" value="'.e(self::TAG_ONE).'"', $html);

        $again = self::editAsDrawn($html);
        $again['links'][1]['url'] = 'https://video.example.org/saw-two';
        $this->patch(self::PAGE, $again)->assertSessionHas('admin.done', 'Session saved');

        $this->assertSame(['PATCH '.self::API, 'PUT '.self::LINKS, 'PUT '.self::LINKS], $this->changes(), 'The facts saved are not sent again.');
        $this->assertSame(self::TAG_ONE, $this->api->callsTo('PUT', self::LINKS)[1]['headers']['If-Match'] ?? null);
    }

    public function test_the_pay_refused_after_the_links_saved_says_so_and_a_second_press_does_not_send_the_links_again(): void
    {
        $this->managingThePay();
        $saved = [['title' => 'Slides', 'url' => 'https://slides.example.org/wood', 'description' => ''], ['title' => 'Safety video', 'url' => 'https://video.example.org/saw-two', 'description' => '']];
        $words = 'Enter an amount in the organization\'s currency.';
        $this->api->respond('GET', self::API, 200, self::withLinks(['payArrangement' => self::pay()]));
        $this->api->respond('GET', self::API, 200, self::withLinks(['etag' => self::TAG_ONE, 'payArrangement' => self::pay(), 'links' => $saved]));
        $this->api->respond('PUT', self::LINKS, 200, self::withLinks(['etag' => self::TAG_ONE, 'links' => $saved]));
        $this->api->respond('PUT', self::API.'/payArrangement', 422, self::refused('currencyRefused', $words, ['amount' => $words]));
        $this->api->respond('PUT', self::API.'/payArrangement', 200, self::pay());
        $form = self::editAsDrawn((string) $this->get(self::EDIT)->assertOk()->getContent());
        $form['links'][1]['url'] = 'https://video.example.org/saw-two';
        $form['pay']['flatAmount'] = '60';

        $this->patch(self::PAGE, $form)->assertRedirect(self::EDIT);

        $this->assertSame(['PUT '.self::LINKS, 'PUT '.self::API.'/payArrangement'], $this->changes());
        $page = $this->get(self::EDIT)->assertOk();
        $page->assertSeeInOrder(['data-testid="othersSaved">'.SeveralCallSave::OTHERS_SAVED.'</div>', 'value="https://video.example.org/saw-two"'], false);

        $this->patch(self::PAGE, self::editAsDrawn((string) $page->getContent()))->assertSessionHas('admin.done', 'Session saved');

        $this->assertSame(['PUT '.self::LINKS, 'PUT '.self::API.'/payArrangement', 'PUT '.self::API.'/payArrangement'], $this->changes(), 'The links saved are not sent again.');
    }

    /**
     * Sign in an admin who reads and manages every session, and script the lists the Edit chooses from.
     */
    private function managing(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptChoices();
    }

    /**
     * Sign in an admin who manages every session and sets the instructors' pay, and script the lists the
     * Edit chooses from.
     */
    private function managingThePay(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::MoneyPersonEarningView, PermissionKey::MoneyPersonPaymentView, PermissionKey::MoneyPayArrangementDelete, PermissionKey::MoneyPayArrangementEdit);
        $this->scriptChoices();
    }

    /**
     * The class as readSession answers an admin who reads every session, with two links of its own and whether
     * the person may set them.
     *
     * @param  array<string, mixed>  $managed  Fields of the managed answer over these.
     * @param  bool  $maySetLinks  Whether the session's answer says the person may set its links.
     * @param  array<string, mixed>  $session  Fields of its calendar part in place of the defaults.
     * @return array<string, mixed>
     */
    private static function withLinks(array $managed = [], bool $maySetLinks = true, array $session = []): array
    {
        return self::managed([
            'links' => [['title' => 'Slides', 'url' => 'https://slides.example.org/wood', 'description' => ''], ['title' => 'Safety video', 'url' => 'https://video.example.org/saw', 'description' => '']],
            'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null,
                'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => $maySetLinks, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false],
            ...$managed,
        ], $session);
    }

    /**
     * A class's own pay as readSession answers it: a flat fee of fifty dollars, one instructor.
     *
     * @return array<string, mixed>
     */
    private static function pay(): array
    {
        return ['type' => 'flat', 'amount' => ['amount' => 5000, 'currency' => 'USD'], 'hours' => null, 'percent' => null, 'materialsFeeCounts' => null,
            'fromProgram' => false, 'shares' => [['personId' => A::id('ann'), 'name' => 'Ann Teacher', 'percent' => 100]], 'sharesEqual' => true];
    }

    /**
     * A document of the program, as the session's answer carries it.
     *
     * @return array<string, mixed>
     */
    private static function handout(): array
    {
        return ['id' => A::id('handout'), 'etag' => '"ra426f763c68a523455ca4e457d33e03c"', 'title' => 'Wood handout', 'description' => '', 'version' => 1, 'bodyFormat' => 'markdown', 'mustBeSigned' => false, 'linkUrl' => null];
    }

    /**
     * Script the session's page for every read: the session given, nobody registered, no seat held and
     * nobody waiting.
     *
     * @param  array<string, mixed>  $session  The session as readSession answers it.
     */
    private function scriptPage(array $session): void
    {
        $this->api->respond('GET', self::API, 200, $session);
        $this->api->fallback('GET', self::API.'/registrations', 200, A::list([]));
        $this->api->fallback('GET', self::API.'/purchases', 200, A::list([]));
        $this->api->fallback('GET', self::API.'/waitlistEntries', 200, A::list([]));
    }

    /**
     * The calls that change something, in the order they were sent.
     *
     * @return list<string>
     */
    private function changes(): array
    {
        return array_values(array_map(static fn (array $call): string => $call['method'].' '.$call['path'],
            array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET')));
    }

    /**
     * The version tags the calls that change something were sent with, in order.
     *
     * @return list<?string>
     */
    private function tags(): array
    {
        return array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null,
            array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET')));
    }

    /**
     * The part of a page from one mark to the next mark after it.
     *
     * @param  string  $html  The page.
     * @param  string  $from  Where it starts.
     * @param  string  $to  Where it ends.
     */
    private static function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertNotFalse($start, 'The page draws '.$from.'.');
        $end = strpos($html, $to, $start);

        return substr($html, $start, $end === false ? null : $end - $start);
    }
}
