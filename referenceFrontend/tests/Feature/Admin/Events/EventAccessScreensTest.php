<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Events\EventAccessLog;
use App\Http\Controllers\Admin\Events\SetEventAccess;
use App\Http\Controllers\Admin\Events\ShowEvent;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\EventAccessWords;
use App\Support\Kit\NoPermission;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Tests\Feature\Admin\PlaceScreensTest;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * What a registration lets its holder into, on an event's admin page (docs/design.md EVT-34, EVT-37): the
 * Access card drawn from the server's answer, Edit access and its form sent whole with the window in
 * seconds, the card redrawn in place, every refusal drawn in the server's words, a list the admin may
 * not see drawn disabled with its places kept, each door kept unlocked by itself (EVT-39) with its time
 * and its refusal beside it, and the Access log of who came in on the class's passes and each unlock.
 * Access is at stake, so each refusal and each disabled control is held here.
 */
final class EventAccessScreensTest extends EventsScreenTestCase
{
    /** The event's page. */
    private const string PAGE = 'http://localhost/admin/events/'.self::EVENT;

    /** The access form's page. */
    private const string FORM = self::PAGE.'/access';

    /** The API's path of the event's access. */
    private const string API = '/api/v1/events/'.self::EVENT.'/access';

    /** The API's path of the event's access record. */
    private const string LOG = '/api/v1/events/'.self::EVENT.'/accessRecords';

    /** The idempotency key a test sends. */
    private const string KEY = 'KeyKeyKeyKeyKeyKeyKeyKeyKeyKey01';

    public function test_the_card_names_the_doors_the_tools_the_window_and_the_outside_doors_from_the_answer(): void
    {
        $this->managing();
        $this->scriptPage(['access' => self::access()]);

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowEvent::ACCESS);

        $this->assertStringContainsString('data-testid="accessDoors">Main building, Wood shop</dd>', $card);
        $this->assertStringContainsString('<li>Laser cutter (waits for an instructor)</li>', $card);
        $this->assertStringContainsString('<li>Table saw (on the pass alone)</li>', $card);
        $this->assertStringContainsString('From 30 minutes before each meeting to 1 minute after it ends', $card);
        $this->assertStringContainsString('data-testid="accessOutsideDoors">Open on the pass alone</dd>', $card);
        $this->assertStringContainsString(EventAccessWords::NOTHING_OPENS, $card);
        $this->assertMatchesRegularExpression('#href="'.preg_quote(self::FORM, '#').'" data-mh-modal(="")? data-mh-target="'.ShowEvent::ACCESS_SAVED.'" data-testid="editAccess"#', $card);
    }

    public function test_an_event_with_nothing_set_says_none_and_the_default_window_and_one_not_registered_here_has_no_card(): void
    {
        $this->managing();
        $this->scriptPage();

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowEvent::ACCESS);

        $this->assertStringContainsString('data-testid="accessDoors">None</dd>', $card);
        $this->assertMatchesRegularExpression('#data-testid="accessTools">\s*None\s*</dd>#', $card);
        $this->assertStringContainsString('From 15 minutes before each meeting to 15 minutes after it ends', $card);
        $this->assertStringContainsString('data-testid="accessOutsideDoors">Wait for an instructor</dd>', $card);

        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed([], ['registration' => 'none']));
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertStringNotContainsString('data-testid="eventAccess"', $html);
        $this->assertStringNotContainsString('data-testid="eventAccessLog"', $html);
    }

    public function test_edit_access_is_disabled_with_the_kits_sentence_for_an_admin_who_may_not_manage_events(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::EventsRegistrationViewAll);
        $this->scriptPage(['access' => self::access()]);

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowEvent::ACCESS);

        InPlace::assertDisabledIn($card, 'editAccess');
        $this->assertStringNotContainsString('href="'.self::FORM.'"', $card);
        $this->assertStringContainsString('Laser cutter', $card, 'The card itself is still drawn.');
    }

    public function test_edit_access_is_disabled_with_its_own_sentence_on_a_canceled_event(): void
    {
        $this->managing();
        $this->scriptPage(['state' => 'canceled', 'publishedAt' => self::at('-1 day')], ['cancellation' => ['canceledAt' => self::at('-1 minute'), 'reason' => 'Ill.']]);

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowEvent::ACCESS);

        InPlace::assertDisabledIn($card, 'editAccess', EventAccessWords::CANCELED);
        $this->assertStringNotContainsString('href="'.self::FORM.'"', $card);
    }

    public function test_the_form_offers_the_areas_as_their_tree_and_the_tools_with_what_is_set_ticked(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['access' => self::access()]));
        $this->scriptPlaces();

        $page = $this->get(self::FORM);

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $this->assertSame([['limit' => '200']], array_map(static fn (array $call): array => $call['query'], $this->api->callsTo('GET', '/api/v1/areas')));
        $this->assertSame([['limit' => '200']], array_map(static fn (array $call): array => $call['query'], $this->api->callsTo('GET', '/api/v1/tools')));
        $this->assertMatchesRegularExpression('#name="access\[areaIds\]\[\]" value="'.A::id('building').'" checked#', $html);
        $this->assertMatchesRegularExpression('#<label class="form-check mh-inside-1">\s*<input class="form-check-input" type="checkbox" name="access\[areaIds\]\[\]" value="'.A::id('shop').'" checked#', $html, 'An area inside another is stepped in.');
        $this->assertMatchesRegularExpression('#name="access\[areaIds\]\[\]" value="'.A::id('classroom').'"\s+data-testid#', $html, 'An area not set is offered unticked.');
        $this->assertMatchesRegularExpression('#name="access\[tools\]\['.A::id('laser').'\]\[on\]" value="1" checked#', $html);
        $this->assertMatchesRegularExpression('#name="access\[tools\]\['.A::id('laser').'\]\[instructorFirst\]" value="1" checked#', $html);
        $this->assertMatchesRegularExpression('#name="access\[tools\]\['.A::id('saw').'\]\[instructorFirst\]" value="1"\s+aria#', $html, 'A tool set on the pass alone is not ticked to wait.');
        $this->assertMatchesRegularExpression('#name="access\[tools\]\['.A::id('drill').'\]\[on\]" value="1"\s*>#', $html, 'A tool not set is offered unticked.');
        $this->assertMatchesRegularExpression('#name="access\[tools\]\['.A::id('drill').'\]\[instructorFirst\]" value="1" checked#', $html, 'A tool first ticked waits for an instructor.');
        $this->assertStringContainsString('data-mh-shown-when="access[tools]['.A::id('drill').'][on]:1"', $html);
        $this->assertStringContainsString('name="access[startsBeforeMinutes]" value="30"', $html);
        $this->assertStringContainsString('name="access[endsAfterMinutes]" value="1"', $html);
        $this->assertDoesNotMatchRegularExpression('#name="access\[instructorFirstAtOutsideDoors\]" value="1" checked#', $html);
        $this->assertSame(2, substr_count($html, EventAccessWords::MOST));
        $this->assertSame(2, substr_count($html, e(EventAccessWords::WAITS_HINT)));
        $this->assertStringContainsString('name="idempotencyKey" value="', $html);
        $this->assertStringNotContainsString('Retired room', $html, 'A retired area is not offered.');
    }

    public function test_save_sends_the_whole_access_with_minutes_as_seconds_and_redraws_the_card_in_place(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptPage(['access' => self::access()]);
        $this->api->answer('PUT', self::API, 200, self::managed(['access' => self::access()]));

        $this->call('PUT', self::FORM, ['etag' => self::EVENT_TAG,
            'idempotencyKey' => self::KEY,
            'access' => [
                'sent' => '1',
                'areaIds' => [A::id('building'), A::id('shop')],
                'tools' => [A::id('laser') => ['on' => '1', 'instructorFirst' => '1'], A::id('saw') => ['on' => '1'], A::id('drill') => ['instructorFirst' => '1']],
                'startsBeforeMinutes' => '30',
                'endsAfterMinutes' => '1',
            ],
        ], [], [], InPlace::fromModal(self::PAGE))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::PAGE);

        $this->assertSame([
            'areaIds' => [A::id('building'), A::id('shop')],
            'tools' => [['toolId' => A::id('laser'), 'instructorFirst' => true], ['toolId' => A::id('saw'), 'instructorFirst' => false]],
            'startsBeforeSeconds' => 1800,
            'endsAfterSeconds' => 60,
            'instructorFirstAtOutsideDoors' => false,
            'unlockAreas' => [],
        ], $this->api->callsTo('PUT', self::API)[0]['body']);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowEvent::ACCESS))->assertOk()->getContent();
        $card = InPlace::part($html, ShowEvent::ACCESS);
        $this->assertStringContainsString('Laser cutter (waits for an instructor)', $card);
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.SetEventAccess::DONE.'</div>', $html);
    }

    public function test_an_unknown_reference_is_drawn_on_the_form_in_the_servers_words_with_what_was_sent(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $words = 'One of the places named is not on record.';
        $this->api->answer('PUT', self::API, 422, self::refused('unknownReference', $words, ['areaIds.0' => $words]));
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());
        $this->scriptPlaces();

        $response = $this->put(self::FORM, ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY, 'access' => ['sent' => '1', 'areaIds' => [A::id('classroom')], 'startsBeforeMinutes' => '10', 'endsAfterMinutes' => '20', 'instructorFirstAtOutsideDoors' => '1']]);

        $response->assertRedirect(self::FORM);
        $html = (string) $this->get(self::FORM)->assertOk()->assertSee('data-testid="refusal"', false)->assertSee($words)->getContent();
        $this->assertMatchesRegularExpression('#name="access\[areaIds\]\[\]" value="'.A::id('classroom').'" checked#', $html, 'What was sent is drawn again.');
        $this->assertStringContainsString('name="access[startsBeforeMinutes]" value="10"', $html);
        $this->assertMatchesRegularExpression('#value="'.A::id('classroom').'" checked\s+data-testid="eventAccessArea">\s*<span class="form-check-label">Classroom</span>\s*</label>\s*<div class="invalid-feedback d-block" data-testid="eventAccessPlaceFault">'.$words.'</div>#', $html, 'The refusal is drawn at the place it names.');
    }

    public function test_a_window_that_is_not_whole_minutes_is_refused_on_its_field_and_nothing_is_sent(): void
    {
        $this->managing();
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());

        $response = $this->put(self::FORM, ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY, 'access' => ['sent' => '1', 'startsBeforeMinutes' => 'soon', 'endsAfterMinutes' => '121']]);

        $response->assertRedirect(self::FORM);
        $html = (string) $this->get(self::FORM)->assertOk()->assertSee('Some of what was entered needs another look.')->getContent();
        $this->assertMatchesRegularExpression('/is-invalid" id="'.SetEventAccess::FORM.'-access-startsBeforeMinutes"/', $html);
        $this->assertMatchesRegularExpression('/is-invalid" id="'.SetEventAccess::FORM.'-access-endsAfterMinutes"/', $html);
        $this->assertStringContainsString('name="access[startsBeforeMinutes]" value="soon"', $html, 'What was typed is drawn again.');
        $this->assertSame([], $this->api->callsTo('PUT', self::API));
    }

    public function test_a_canceled_event_is_refused_in_the_servers_words(): void
    {
        $this->managing();
        $words = 'This event is canceled, so its access does not change.';
        $this->api->answer('PUT', self::API, 409, self::refused('eventCanceled', $words));
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());

        $this->assertBackWithRefusal($this->put(self::FORM, ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY, 'access' => ['sent' => '1', 'startsBeforeMinutes' => '15', 'endsAfterMinutes' => '15']]), self::FORM, $words);
    }

    public function test_a_list_the_admin_may_not_see_is_disabled_with_the_kits_sentence_and_its_places_are_kept(): void
    {
        $this->managing();
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['access' => self::access()]));

        $html = (string) $this->get(self::FORM)->assertOk()->getContent();

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/areas'), 'A list the admin may not see is not asked for.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/tools'));
        $this->assertMatchesRegularExpression('#<fieldset class="mb-3" data-testid="eventAccessAreas" disabled>#', $html);
        $this->assertMatchesRegularExpression('#<fieldset class="mb-3" data-testid="eventAccessTools" disabled>#', $html);
        $this->assertSame(2, substr_count($html, '<div class="form-hint">'.NoPermission::WORDS.'</div>'));
        $this->assertStringContainsString('data-testid="eventAccessKeptArea">Wood shop</p>', $html);
        $this->assertStringContainsString('data-testid="eventAccessKeptTool">Laser cutter</p>', $html);
        $this->assertStringContainsString('<input type="hidden" name="access[areaIds][]" value="'.A::id('shop').'">', $html);
        $this->assertStringContainsString('<input type="hidden" name="access[tools]['.A::id('laser').'][instructorFirst]" value="1">', $html);
        $this->assertStringNotContainsString('<input type="hidden" name="access[tools]['.A::id('saw').'][instructorFirst]"', $html, 'A kept tool on the pass alone is kept so.');

        $this->api->answer('PUT', self::API, 200, self::managed(['access' => self::access()]));
        $this->put(self::FORM, ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY, 'access' => [
            'sent' => '1',
            'areaIds' => [A::id('building'), A::id('shop')],
            'tools' => [A::id('laser') => ['on' => '1', 'instructorFirst' => '1'], A::id('saw') => ['on' => '1']],
            'startsBeforeMinutes' => '30',
            'endsAfterMinutes' => '1',
        ]])->assertRedirect(self::PAGE);
        $body = $this->api->callsTo('PUT', self::API)[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame([A::id('building'), A::id('shop')], $body['areaIds']);
    }

    public function test_a_save_that_changes_nothing_sends_back_what_was_read_to_the_second(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $access = [...self::access(), 'startsBeforeSeconds' => 90, 'endsAfterSeconds' => 45];
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['access' => $access]));
        $this->scriptPlaces();
        $this->api->answer('PUT', self::API, 200, self::managed(['access' => $access]));

        $html = (string) $this->get(self::FORM)->assertOk()->getContent();
        $this->assertStringContainsString('name="access[startsBeforeMinutes]" value="1"', $html);
        $this->put(self::FORM, self::fieldsOf($html, 'eventAccessForm'))->assertRedirect(self::PAGE);

        $this->assertSame([
            'areaIds' => [A::id('building'), A::id('shop')],
            'tools' => [['toolId' => A::id('laser'), 'instructorFirst' => true], ['toolId' => A::id('saw'), 'instructorFirst' => false]],
            'startsBeforeSeconds' => 90,
            'endsAfterSeconds' => 45,
            'instructorFirstAtOutsideDoors' => false,
            'unlockAreas' => [],
        ], $this->api->callsTo('PUT', self::API)[0]['body'], 'What is sent is what was read, the window to the second.');
    }

    public function test_a_window_changed_is_sent_as_the_minutes_typed_and_the_card_says_a_window_to_the_second(): void
    {
        $this->managing();
        $access = [...self::access(), 'startsBeforeSeconds' => 90, 'endsAfterSeconds' => 45];
        $this->scriptPage(['access' => $access]);
        $this->api->answer('PUT', self::API, 200, self::managed(['access' => $access]));

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowEvent::ACCESS);
        $this->assertStringContainsString('From 1 minute 30 seconds before each meeting to 45 seconds after it ends', $card);

        $this->put(self::FORM, ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY, 'access' => ['sent' => '1', 'startsBeforeMinutes' => '2', 'endsAfterMinutes' => '0', 'drawnSeconds' => ['startsBeforeMinutes' => '90', 'endsAfterMinutes' => '45']]])->assertRedirect(self::PAGE);
        $body = $this->api->callsTo('PUT', self::API)[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame([120, 45], [$body['startsBeforeSeconds'], $body['endsAfterSeconds']], 'A field changed sends the minutes typed; one left as drawn its seconds.');
    }

    public function test_both_lists_are_offered_only_under_the_permission_the_server_checks_places_against(): void
    {
        $this->managing(PermissionKey::AccessToolView);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());

        $html = (string) $this->get(self::FORM)->assertOk()->getContent();

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/tools'), 'Seeing tools alone offers no tool the server would refuse.');
        $this->assertMatchesRegularExpression('#<fieldset class="mb-3" data-testid="eventAccessTools" disabled>#', $html);
    }

    public function test_a_retired_place_still_set_is_marked_and_the_list_says_to_untick_it(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $access = [...self::access(), 'areas' => [['id' => A::id('retired'), 'etag' => '"r101b01543ff7e8be9819a05c2bc79db0"', 'name' => 'Retired room']]];
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['access' => $access]));
        $this->scriptPlaces();

        $html = (string) $this->get(self::FORM)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#value="'.A::id('retired').'" checked\s+data-testid="eventAccessArea">\s*<span class="form-check-label">Retired room '.preg_quote(EventAccessWords::RETIRED_MARK, '#').'</span>#', $html);
        $this->assertSame(1, substr_count($html, EventAccessWords::RETIRED_HINT), 'Only the list that draws one says it.');
        $this->assertStringNotContainsString('Main building '.EventAccessWords::RETIRED_MARK, $html);
    }

    public function test_the_form_draws_a_door_kept_unlocked_with_its_time_and_one_not_set_from_the_first_meetings_window(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['access' => self::unlocking()]));
        $this->scriptPlaces();

        $html = (string) $this->get(self::FORM)->assertOk()->getContent();

        $shop = self::unlockOf($html, A::id('shop'));
        $this->assertMatchesRegularExpression('#name="access\[unlock\]\['.A::id('shop').'\]\[on\]" value="1" checked#', $shop);
        $this->assertStringContainsString('name="access[unlock]['.A::id('shop').'][hours]" value="2"', $shop);
        $this->assertStringContainsString('name="access[unlock]['.A::id('shop').'][minutes]" value="30"', $shop);
        $this->assertStringContainsString('name="access[unlock]['.A::id('shop').'][drawnSeconds]" value="9000"', $shop);
        $this->assertStringContainsString('data-mh-shown-when="access[areaIds][]:'.A::id('shop').'"', $shop, 'With script on the line shows only while its door is ticked.');
        $this->assertStringContainsString('From 30 minutes before each meeting. Up to 8 hours. Anyone can walk in, unrecorded.', $shop);
        $this->assertStringContainsString('max="8"', $shop, 'The hours are offered up to the limit.');
        $building = self::unlockOf($html, A::id('building'));
        $this->assertDoesNotMatchRegularExpression('#\[on\]" value="1" checked#', $building, 'A door not set starts unticked.');
        $this->assertStringContainsString('[hours]" value="2"', $building);
        $this->assertStringContainsString('[minutes]" value="31"', $building, 'It starts at the first meeting\'s window: 30 minutes, 2 hours and 1 minute.');
        $this->assertStringContainsString('[drawnSeconds]" value="9060"', $building);
    }

    public function test_a_door_not_set_starts_cut_at_the_limit_the_organization_answers(): void
    {
        $this->api->answer('GET', '/api/v1/organization', 200, ['etag' => '"rd4affd1eac5302007633a3b3dd08cbb4"', ...A::organization(self::ZONE), 'doorUnlockMaxSeconds' => 5400, 'gravatarEnabled' => true]);
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['access' => self::access()]));
        $this->scriptPlaces();

        $building = self::unlockOf((string) $this->get(self::FORM)->assertOk()->getContent(), A::id('building'));

        $this->assertStringContainsString('[hours]" value="1"', $building);
        $this->assertStringContainsString('[minutes]" value="30"', $building);
        $this->assertStringContainsString('max="1"', $building);
        $this->assertStringContainsString('Up to 1 hour 30 minutes.', $building);
    }

    public function test_save_sends_each_ticked_door_kept_unlocked_its_drawn_seconds_or_the_time_typed_and_none_for_an_unticked_one(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptPage(['access' => self::unlocking()]);
        $this->api->answer('PUT', self::API, 200, self::managed(['access' => self::unlocking()]));

        $this->put(self::FORM, ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY, 'access' => [
            'sent' => '1',
            'areaIds' => [A::id('building'), A::id('shop'), A::id('classroom')],
            'startsBeforeMinutes' => '30',
            'endsAfterMinutes' => '1',
            'unlock' => [
                A::id('building') => ['on' => '1', 'hours' => '1', 'minutes' => '15', 'drawnSeconds' => '9060'],
                A::id('shop') => ['on' => '1', 'hours' => '2', 'minutes' => '31', 'drawnSeconds' => '9090'],
                A::id('classroom') => ['hours' => '3', 'minutes' => '0', 'drawnSeconds' => '10800'],
                A::id('retired') => ['on' => '1', 'hours' => '3', 'minutes' => '0'],
            ],
        ]])->assertRedirect(self::PAGE);

        $body = $this->api->callsTo('PUT', self::API)[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame([['areaId' => A::id('building'), 'unlockSeconds' => 4500], ['areaId' => A::id('shop'), 'unlockSeconds' => 9090]], $body['unlockAreas'], 'A time changed is sent as typed, one left as drawn to the second, and a door unticked or not ticked is not sent.');
    }

    public function test_a_save_that_changes_nothing_sends_the_doors_kept_unlocked_as_they_were_read(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $access = self::unlocking(9010);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['access' => $access]));
        $this->scriptPlaces();
        $this->api->answer('PUT', self::API, 200, self::managed(['access' => $access]));

        $this->put(self::FORM, self::fieldsOf((string) $this->get(self::FORM)->assertOk()->getContent(), 'eventAccessForm'))->assertRedirect(self::PAGE);

        $body = $this->api->callsTo('PUT', self::API)[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame([['areaId' => A::id('shop'), 'unlockSeconds' => 9010]], $body['unlockAreas']);
    }

    public function test_where_the_doors_are_drawn_disabled_their_unlock_is_drawn_disabled_and_carried_as_it_is(): void
    {
        $this->managing();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['access' => self::unlocking()]));
        $this->api->answer('PUT', self::API, 200, self::managed(['access' => self::unlocking()]));

        $html = (string) $this->get(self::FORM)->assertOk()->getContent();

        $doors = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('fieldset[data-testid="eventAccessAreas"]');
        $this->assertNotNull($doors);
        $this->assertTrue($doors->hasAttribute('disabled'));
        $line = $doors->querySelector('[data-testid="eventAccessUnlock"]');
        $this->assertNotNull($line, 'The door kept unlocked is drawn inside the disabled list.');
        $this->assertSame('2', $line->querySelector('[data-testid="eventAccessUnlockHours"]')?->getAttribute('value'));
        $this->assertFalse($line->hasAttribute('data-mh-shown-when'));
        $this->put(self::FORM, self::fieldsOf($html, 'eventAccessForm'))->assertRedirect(self::PAGE);
        $body = $this->api->callsTo('PUT', self::API)[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame([['areaId' => A::id('shop'), 'unlockSeconds' => 9000]], $body['unlockAreas']);
    }

    public function test_a_time_above_the_limit_is_drawn_beside_its_door_in_the_servers_words_with_what_was_sent(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $words = 'A door can be kept unlocked for at most 8 hours.';
        $this->api->answer('PUT', self::API, 400, self::refused('malformed', $words, ['unlockAreas.1.unlockSeconds' => $words]));
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['access' => self::unlocking()]));
        $this->scriptPlaces();

        $this->put(self::FORM, ['etag' => self::EVENT_TAG, 'idempotencyKey' => self::KEY, 'access' => [
            'sent' => '1', 'areaIds' => [A::id('building'), A::id('shop')], 'startsBeforeMinutes' => '30', 'endsAfterMinutes' => '1',
            'unlock' => [A::id('building') => ['on' => '1', 'hours' => '1', 'minutes' => '0'], A::id('shop') => ['on' => '1', 'hours' => '9', 'minutes' => '5', 'drawnSeconds' => '9000']],
        ]])->assertRedirect(self::FORM);

        $html = (string) $this->get(self::FORM)->assertOk()->getContent();
        $shop = self::unlockOf($html, A::id('shop'));
        $this->assertStringContainsString('data-testid="eventAccessUnlockFault">'.$words.'</div>', $shop);
        $this->assertStringContainsString('[hours]" value="9"', $shop, 'What was sent is drawn again.');
        $this->assertStringContainsString('[minutes]" value="5"', $shop);
        $this->assertStringNotContainsString('eventAccessUnlockFault', self::unlockOf($html, A::id('building')));
    }

    public function test_the_card_says_each_door_kept_unlocked_and_for_how_long_and_nothing_where_none_is(): void
    {
        $this->managing();
        $this->scriptPage(['access' => self::unlocking()]);

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowEvent::ACCESS);

        $this->assertStringContainsString('<li>Wood shop: kept unlocked for 2 hours 30 minutes from 30 minutes before each meeting.</li>', $card);
        $this->assertStringContainsString('data-testid="accessDoors">Main building, Wood shop', $card);
    }

    public function test_the_access_log_draws_an_unlock_of_a_door_as_a_row_tagged_unlocked_until_when(): void
    {
        $this->managing();
        $this->scriptPage();
        $until = self::at('+3 hours');
        $this->api->answer('GET', self::LOG, 200, A::list([
            ['etag' => '"r972d4ecd411272ad2f43148a79800aa1"', ...self::record('unlock', '-5 minutes', true, null, null), 'action' => 'unlock', 'credentialType' => null, 'eventRegistrationId' => null, 'event' => ['id' => self::EVENT, 'etag' => '"r8a1b52a83fedf694f8ff3e0f632184b5"', 'title' => 'Safety class one'], 'unlockedUntil' => $until],
        ]));

        $log = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'eventAccessLog');

        $this->assertMatchesRegularExpression('#data-testid="accessLogWho"[^>]*>—</td>#', $log);
        $this->assertMatchesRegularExpression('#data-testid="accessLogWhere"[^>]*>Main building</td>#', $log);
        $this->assertMatchesRegularExpression('#data-testid="accessLogCredential"[^>]*>—</td>#', $log);
        $this->assertMatchesRegularExpression('#<span class="badge bg-warning-lt" data-testid="accessLogUnlock">Unlocked</span>\s*until '.CarbonImmutable::parse($until)->setTimezone(self::ZONE)->format('g:i A').'#', $log);
        $this->assertStringNotContainsString('>Allowed</span>', $log);
    }

    public function test_the_access_log_lists_who_came_in_newest_first_with_only_what_the_server_gave(): void
    {
        $this->managing();
        $this->scriptPage();
        $this->api->answer('GET', self::LOG, 200, A::list([
            self::record('first', '-5 minutes', true, null, ['id' => A::id('greta'), 'etag' => '"r199b86691db50e10851561f709a9770c"', 'name' => 'Greta Sample'], null, ['id' => A::id('building'), 'etag' => '"ra0fdaa3b74b0d6aada41b344625edaf1"', 'name' => 'Main building']),
            self::record('second', '-10 minutes', false, 'passNotValidHere', null, ['id' => A::id('laser'), 'etag' => '"rb0eb5993a9fd0881456b65814f43e95e"', 'name' => 'Laser cutter'], null),
        ]));

        $log = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'eventAccessLog');

        $this->assertSame(['limit' => '25'], $this->api->callsTo('GET', self::LOG)[0]['query']);
        $this->assertSame(2, substr_count($log, 'data-testid="accessLogRow"'));
        $this->assertLessThan(strpos($log, 'Laser cutter'), strpos($log, 'Greta Sample'), 'Newest first, as the server answers.');
        $this->assertMatchesRegularExpression('#data-testid="accessLogWhere"[^>]*>Main building</td>#', $log);
        $this->assertMatchesRegularExpression('#data-testid="accessLogWhere"[^>]*>Laser cutter</td>#', $log, 'A tool is named before an area.');
        $this->assertMatchesRegularExpression('#data-testid="accessLogCredential"[^>]*>Class pass</td>#', $log);
        $this->assertStringContainsString('>Allowed</span>', $log);
        $this->assertStringContainsString('>Pass not valid here</span>', $log);
        $this->assertMatchesRegularExpression('#data-testid="accessLogWho"[^>]*>—</td>#', $log, 'A person the server gave as null is a dash.');
        $this->assertStringNotContainsString('mhp_', $log, 'Nothing scanned is drawn.');
        $this->assertStringNotContainsString('Sample reader', $log, 'The hardware is not drawn.');
    }

    public function test_the_access_log_says_nobody_scanned_and_pages_in_place(): void
    {
        $this->managing();
        $this->scriptPage();

        $empty = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'eventAccessLog');
        $this->assertStringContainsString(EventAccessWords::NO_SCANS, $empty);

        $this->api->answer('GET', self::LOG, 200, A::list([self::record('first', '-5 minutes')], 'NextCursorNextCursor01'));
        $this->api->answer('GET', self::LOG, 200, A::list([self::record('second', '-1 day')]));
        $first = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'eventAccessLog');
        $next = self::PAGE.'?'.EventAccessLog::CURSOR.'=NextCursorNextCursor01';
        $this->assertStringContainsString('href="'.$next.'" rel="next" data-testid="nextPage" data-mh-target="eventAccessLog"', $first);

        $second = InPlace::part((string) $this->get($next, InPlace::read('eventAccessLog'))->assertOk()->getContent(), 'eventAccessLog');
        $this->assertSame(['cursor' => 'NextCursorNextCursor01', 'limit' => '25'], $this->api->callsTo('GET', self::LOG)[2]['query']);
        $this->assertStringContainsString('data-id="'.A::id('second').'"', $second);
    }

    public function test_the_access_log_is_disabled_with_the_kits_sentence_for_an_admin_who_may_not_see_every_registration(): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::EventsEventManage);
        $this->scriptPage();

        $log = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'eventAccessLog');

        InPlace::assertDisabledIn($log, 'showAccessLog');
        $this->assertStringContainsString(NoPermission::WORDS, $log);
        $this->assertSame([], $this->api->callsTo('GET', self::LOG), 'Nothing is read for an admin who may not see it.');
    }

    public function test_the_access_log_asks_the_admin_to_confirm_it_is_them_only_when_they_ask_for_it(): void
    {
        $this->managing();
        $this->scriptPage();
        $this->api->answer('GET', self::LOG, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('GET', self::LOG, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('GET', self::LOG, 200, A::list([self::record('first', '-5 minutes')]));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->answer('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204);

        $log = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'eventAccessLog');
        $this->assertStringContainsString(EventAccessWords::CONFIRM_FIRST, $log);
        $this->assertMatchesRegularExpression('#href="'.preg_quote(self::PAGE.'?'.EventAccessLog::SHOW.'=1#eventAccessLog', '#').'" data-mh-page(="")? data-testid="showAccessLog"#', $log);
        $this->assertCount(0, $this->api->callsTo('POST', '/api/v1/frontendReauthentications'), 'Opening the page asks no dialog.');

        $this->get(self::PAGE.'?'.EventAccessLog::SHOW.'=1')->assertOk()->assertSee('data-testid="confirmDialog"', false);
        $calls = $this->api->callsTo('POST', '/api/v1/frontendReauthentications');
        $this->assertCount(1, $calls);
        $body = $calls[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame([EventAccessLog::OPERATION, []], [$body['operationId'], $body['pathParameters']]);
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog);

        $this->post(Reauthentications::PAGE_ANSWER_PATH, [Reauthentications::STATE_FIELD => $dialog['state'], Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])
            ->assertRedirect('/admin/events/'.self::EVENT.'?'.EventAccessLog::SHOW.'=1');
        $this->assertStringContainsString('data-testid="accessLogRow"', InPlace::part((string) $this->get(self::PAGE.'?'.EventAccessLog::SHOW.'=1')->assertOk()->getContent(), 'eventAccessLog'));
    }

    /**
     * Sign in an admin who manages events and sees every registration, with any more permissions.
     *
     * @param  PermissionKey  ...$more  The permissions beside.
     */
    private function managing(PermissionKey ...$more): void
    {
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::EventsEventManage, PermissionKey::EventsRegistrationViewAll, ...$more);
    }

    /**
     * Script the event's page for every read: a draft class people register for here, nobody registered,
     * no seat held and nobody waiting.
     *
     * @param  array<string, mixed>  $managed  Fields of the managed answer in place of the defaults.
     * @param  array<string, mixed>  $event  Fields of its calendar part in place of the defaults.
     */
    private function scriptPage(array $managed = [], array $event = []): void
    {
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::managed($managed, $event));
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT.'/registrations', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT.'/purchases', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT.'/waitlistEntries', 200, A::list([]));
    }

    /**
     * What a form drawn in a page sends as it stands: every field it holds that is not disabled, a box
     * only where ticked, read from the page as the browser reads it.
     *
     * @param  string  $html  The page.
     * @param  string  $testid  The form's `data-testid`.
     * @return array<string, mixed>
     */
    private static function fieldsOf(string $html, string $testid): array
    {
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('form[data-testid="'.$testid.'"]');
        self::assertNotNull($form, 'The page draws the form.');
        $pairs = [];
        foreach ($form->querySelectorAll('input') as $input) {
            $type = $input->getAttribute('type') ?? 'text';
            if ($input->hasAttribute('disabled') || $input->closest('fieldset[disabled]') !== null || (in_array($type, ['checkbox', 'radio'], true) && ! $input->hasAttribute('checked'))) {
                continue;
            }
            $pairs[] = rawurlencode((string) $input->getAttribute('name')).'='.rawurlencode((string) ($input->getAttribute('value') ?? ''));
        }
        parse_str(implode('&', $pairs), $fields);

        /** @var array<string, mixed> $fields Each field by its name, nested as PHP reads a form. */
        return $fields;
    }

    /**
     * Script the areas and the tools the form offers: a building with a shop inside it, a classroom, a
     * retired room; a laser cutter, a table saw and a drill.
     */
    private function scriptPlaces(): void
    {
        $retired = PlaceScreensTest::area('retired', 'Retired room');
        $retired['retiredAt'] = PlaceScreensTest::moment();
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([
            PlaceScreensTest::area('shop', 'Wood shop', 'building'),
            PlaceScreensTest::area('building', 'Main building'),
            PlaceScreensTest::area('classroom', 'Classroom'),
            $retired,
        ]));
        $this->api->fallback('GET', '/api/v1/tools', 200, A::list([
            PlaceScreensTest::tool('saw', 'Table saw'),
            PlaceScreensTest::tool('laser', 'Laser cutter'),
            PlaceScreensTest::tool('drill', 'Drill'),
        ]));
    }

    /**
     * An event's access as the server answers it: two areas, a tool that waits and one that does not, a
     * window of half an hour before and a minute after, and outside doors on the pass alone.
     *
     * @return array<string, mixed>
     */
    private static function access(): array
    {
        return [
            'areas' => [['id' => A::id('building'), 'etag' => '"ra0fdaa3b74b0d6aada41b344625edaf1"', 'name' => 'Main building'], ['id' => A::id('shop'), 'etag' => '"r2ab19db152729b0e520bd381759974c8"', 'name' => 'Wood shop']],
            'tools' => [['tool' => ['id' => A::id('laser'), 'etag' => '"rb0eb5993a9fd0881456b65814f43e95e"', 'name' => 'Laser cutter'], 'instructorFirst' => true], ['tool' => ['id' => A::id('saw'), 'etag' => '"rdb2b50b9c4fde98d087b000a9b0fb151"', 'name' => 'Table saw'], 'instructorFirst' => false]],
            'startsBeforeSeconds' => 1800,
            'endsAfterSeconds' => 60,
            'instructorFirstAtOutsideDoors' => false,
            'unlockAreas' => [],
        ];
    }

    /**
     * An event's access as {@see access()} gives it, with the wood shop kept unlocked.
     *
     * @param  int  $seconds  How long the shop is kept unlocked.
     * @return array<string, mixed>
     */
    private static function unlocking(int $seconds = 9000): array
    {
        return [...self::access(), 'unlockAreas' => [['area' => ['id' => A::id('shop'), 'etag' => '"r2ab19db152729b0e520bd381759974c8"', 'name' => 'Wood shop'], 'unlockSeconds' => $seconds]]];
    }

    /**
     * The markup of one door's unlock line on the form.
     *
     * @param  string  $html  The form's page.
     * @param  string  $areaId  The door's area.
     */
    private static function unlockOf(string $html, string $areaId): string
    {
        $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        foreach ($page->querySelectorAll('[data-testid="eventAccessUnlock"]') as $line) {
            if ($line->querySelector('input[name="access[unlock]['.$areaId.'][on]"]') !== null) {
                return $page->saveHtml($line);
            }
        }
        self::fail('The form draws the unlock of '.$areaId.'.');
    }

    /**
     * A scan of a class pass as listEventAccessRecords answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $ago  When it was answered, from now.
     * @param  bool  $allowed  Whether it allowed.
     * @param  ?string  $reason  Why it refused; null where it allowed.
     * @param  ?array<string, string>  $person  Whose pass it was, as the server gives it; null where it gives none.
     * @param  ?array<string, string>  $tool  The tool it was at; null for none.
     * @param  ?array<string, string>  $area  The area it was at; null for none.
     * @return array<string, mixed>
     */
    private static function record(string $word, string $ago, bool $allowed = true, ?string $reason = null, ?array $person = ['id' => 'PersonPersonPersonPe01', 'etag' => '"r1b06bce8e58d8d3af975135e2852ad40"', 'name' => 'Greta Sample'], ?array $tool = null, ?array $area = ['id' => 'AreaAreaAreaAreaArea01', 'etag' => '"r583219be29a23f98b9a66ee483107241"', 'name' => 'Main building']): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r514a3527f3e29466d1631dde9e0c07cd"',
            'checkedAt' => self::at($ago),
            'action' => 'start',
            'allowed' => $allowed,
            'reason' => $reason,
            'credentialType' => 'classPass',
            'person' => $person,
            'tool' => $tool,
            'area' => $area,
            'hardware' => ['id' => A::id('reader'), 'etag' => '"rd0549e97ad831df27b442c27abe9df42"', 'name' => 'Sample reader'],
            'eventRegistrationId' => A::id('registration'),
            'ruleRefusal' => null,
            'event' => null,
            'unlockedUntil' => null,
        ];
    }
}
