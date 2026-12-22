<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Sessions\SessionAccessLog;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\SessionAccessWords;
use App\Support\Kit\NoPermission;
use App\Support\Kit\Pills;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Tests\Feature\Admin\PlaceScreensTest;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * What a registration lets its holder into, on a session's admin page (docs/design.md EVT-34, EVT-37, EVT-39):
 * the Access card drawn from the server's answer with no press of its own; the Access group of the session's
 * Edit, drawn from the session while people register here, sent whole only where it changed, inside the facts'
 * call, the first of the save, with the tag the form carries; the access refused with what was typed kept at
 * its door; the group disabled without the session's permission, a list the
 * person may not see carried unchanged, and the group following the range chosen for a session of a run; and
 * the Access log of who came in on the class's passes and each unlock. The behaviour of each field of the group is the shared
 * partial's, held by the program form's tests.
 */
final class SessionAccessScreensTest extends SessionsScreenTestCase
{
    /** The session's page. */
    private const string PAGE = 'http://localhost/admin/sessions/'.self::EVENT;

    /** The session's Edit. */
    private const string EDIT = self::PAGE;

    /** The session's tag as a save answers it. */
    private const string TAG_TWO = '"r9e8d7c6b5a49382716051f2e3d4c5b6a"';

    /** The API's path of the session, whose change carries its access. */
    private const string API = '/api/v1/sessions/'.self::EVENT;

    /** The API's path of the session's access record. */
    private const string LOG = '/api/v1/sessions/'.self::EVENT.'/accessRecords';

    public function test_the_section_access_draws_the_places_as_one_line_of_pills_and_the_window(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptPage(['access' => self::access()]);

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $section = (string) HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-testid="sectionAccess"]')?->outerHTML;

        $this->assertStringContainsString('data-testid="eventEditAccess"', $section);
        $this->assertStringContainsString('Main building', $section);
        $this->assertStringContainsString('Laser engraver', $section);
        $this->assertStringContainsString('<legend class="form-label">'.SessionAccessWords::LINE.'</legend>', $section);
        $this->assertStringContainsString('src="/assets/pillsField.js?v=', $html);
        $this->assertStringContainsString('data-mh-enabled-when="accessFollowsProgram:"', $section, 'Its rows stand open while the switch Use the program\'s access is off.');
        $this->assertStringContainsString('Use the program\'s access', $section);
        $this->assertStringContainsString('href="#eventProgramSection"', $html, 'The head links to the tab it stands on.');
    }

    public function test_the_section_draws_the_window_each_tools_wait_and_the_outside_doors_from_the_answer(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptChoices();
        $this->scriptPlaces();
        $this->scriptPage(['access' => self::access()]);

        $section = (string) HTMLDocument::createFromString((string) $this->get(self::PAGE)->assertOk()->getContent(), LIBXML_NOERROR)->querySelector('[data-testid="sectionAccess"]')?->outerHTML;

        $this->assertMatchesRegularExpression('#<input type="hidden" name="access\[areaIds\]\[\]" value="'.A::id('shop').'"\s*>#', $section);
        $this->assertMatchesRegularExpression('#name="access\[tools\]\['.A::id('laser').'\]\[instructorFirst\]" value="1" checked#', $section, 'The laser cutter waits for an instructor.');
        $this->assertDoesNotMatchRegularExpression('#name="access\[tools\]\['.A::id('saw').'\]\[instructorFirst\]" value="1" checked#', $section, 'The table saw opens on the pass alone.');
        $this->assertStringContainsString('name="access[startsBeforeMinutes]" value="30"', $section);
        $this->assertStringContainsString('name="access[endsAfterMinutes]" value="1"', $section);
        $this->assertDoesNotMatchRegularExpression('#name="access\[instructorFirstAtOutsideDoors\]"[^>]*checked#', $section, 'Outside doors open on the pass alone.');
    }

    public function test_an_event_with_nothing_set_draws_nothing_ticked_and_the_default_window_and_one_not_registered_here_has_no_access_log(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptChoices();
        $this->scriptPlaces();
        $this->scriptPage(['access' => [...self::access(), 'areas' => [], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true]]);

        $section = (string) HTMLDocument::createFromString((string) $this->get(self::PAGE)->assertOk()->getContent(), LIBXML_NOERROR)->querySelector('[data-testid="sectionAccess"]')?->outerHTML;

        $this->assertDoesNotMatchRegularExpression('#name="access\[(areaIds\]\[\]|tools\]\[[^\]]+\]\[on\])" value="[^"]*" checked#', $section, 'No door and no tool is ticked.');
        $this->assertStringContainsString('name="access[startsBeforeMinutes]" value="15"', $section);
        $this->assertStringContainsString('name="access[endsAfterMinutes]" value="15"', $section);
        $this->assertMatchesRegularExpression('#name="access\[instructorFirstAtOutsideDoors\]"[^>]*checked#', $section, 'Outside doors wait for an instructor.');

        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['access' => self::access()], ['registration' => 'none']));
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertStringNotContainsString('data-testid="eventEditAccess"', $html, 'Its fields stand only where people register for the program here.');
        $this->assertStringNotContainsString('data-testid="eventAccessLog"', $html);
    }

    public function test_a_canceled_events_access_is_drawn_closed_and_the_old_form_is_gone(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptPage(['state' => 'canceled', 'publishedAt' => self::at('-1 day'), 'access' => self::access()], ['cancellation' => ['canceledAt' => self::at('-1 minute'), 'reason' => 'Ill.']]);

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringContainsString('<fieldset disabled data-testid="eventAccessGroup">', $html, 'Its group is closed with every other of a canceled session.');
        $this->assertStringContainsString('Laser engraver', $html);
        $this->assertStringNotContainsString('data-testid="eventAccessNoPermission"', $html, 'It is closed for its state, not for want of a permission.');
        $this->get(self::PAGE.'/access')->assertNotFound();
        $this->put(self::PAGE.'/access', ['etag' => self::EVENT_TAG, 'access' => ['sent' => '1', 'startsBeforeMinutes' => '15', 'endsAfterMinutes' => '15']]);
        $this->assertSame([], $this->changes(), 'Nothing answers at the old address.');
    }

    public function test_edit_draws_access_after_the_prices_and_seats_from_the_event_while_people_register_here(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['access' => self::unlocking()]));
        $this->scriptPlaces();

        $page = $this->get(self::EDIT)->assertOk();

        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['data-testid="eventPriceFields"', 'data-testid="eventEditAccess" data-mh-enabled-when="accessFollowsProgram:">', '<legend class="form-label">'.SessionAccessWords::LINE.'</legend>'], false);
        $group = self::element($html, 'fieldset[data-testid="eventAccessGroup"]');
        $this->assertFalse($group->hasAttribute('disabled'));
        $this->assertFalse($group->hasAttribute('data-mh-shown-when'), 'A session of no run asks no range.');
        $this->assertStringContainsString('name="access[drawn]" value="'.A::id('building').' '.A::id('shop').'|'.A::id('laser').':1:- '.A::id('saw').':0:-|1800|60|0|'.A::id('shop').':9000"', $html);
        $this->assertMatchesRegularExpression('#<input type="hidden" name="access\[areaIds\]\[\]" value="'.A::id('building').'"\s*>#', $html);
        $this->assertStringNotContainsString('value="'.A::id('classroom').'"', $html, 'A place not set is not drawn: it is added through the search.');
        $this->assertMatchesRegularExpression('#name="access\[tools\]\['.A::id('laser').'\]\[instructorFirst\]" value="1" checked#', $html);
        $this->assertStringContainsString('name="access[startsBeforeMinutes]" value="30"', $html);
        $shop = self::unlockOf($html, A::id('shop'));
        $this->assertMatchesRegularExpression('#name="access\[unlock\]\['.A::id('shop').'\]\[on\]" value="1" checked#', $shop);
        $this->assertStringContainsString('[hours]" value="2"', $shop);
        $this->assertStringContainsString('[minutes]" value="30"', $shop);
        $building = self::unlockOf($html, A::id('building'));
        $this->assertStringContainsString('[minutes]" value="31"', $building, 'A door not set starts at the session\'s window: 30 minutes, 2 hours and 1 minute.');
    }

    public function test_save_sends_only_what_changed_with_the_access_inside_the_facts_call_with_the_forms_tag(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptChoices();
        $this->scriptPlaces();
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::general());
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent(), 'eventFactsForm');

        $this->patch(self::PAGE, $form)->assertSessionHas('admin.done', 'Nothing changed');
        $this->assertSame([], $this->changes(), 'A form left as drawn sends nothing, its access among it.');

        $this->api->respond('PATCH', self::API, 200, self::general(['etag' => self::TAG_TWO]));
        $form['note'] = 'Bring gloves.';
        $form['access']['startsBeforeMinutes'] = '20';

        $this->patch(self::PAGE, $form)->assertRedirect(self::PAGE)->assertSessionHas('admin.done', 'Session saved');

        $this->assertSame(['PATCH '.self::API], $this->changes(), 'The access goes inside the facts\' call.');
        $this->assertSame(self::EVENT_TAG, $this->api->callsTo('PATCH', self::API)[0]['headers']['If-Match'] ?? null, 'It goes with the tag the form carries.');
        $this->assertSame(['note' => 'Bring gloves.', 'access' => [
            'areaIds' => [A::id('building'), A::id('shop')],
            'tools' => [['toolId' => A::id('laser'), 'instructorFirst' => true], ['toolId' => A::id('saw'), 'instructorFirst' => false]],
            'startsBeforeSeconds' => 1200,
            'endsAfterSeconds' => 60,
            'instructorFirstAtOutsideDoors' => false,
            'unlockAreas' => [],
        ]], $this->api->callsTo('PATCH', self::API)[0]['body'], 'The access is sent whole, the window left as drawn to the second.');
    }

    public function test_a_refusal_with_nothing_saved_keeps_the_typed_access_and_draws_a_place_at_fault_at_its_door(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptChoices();
        $this->scriptPlaces();
        $words = 'Choose areas you can see.';
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['access' => self::access()]));
        $this->api->respond('PATCH', self::API, 422, self::refused('unknownReference', $words, ['access.areaIds.2' => $words]));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent(), 'eventFactsForm');
        $form['note'] = 'Bring gloves.';
        $form['access']['areaIds'][] = A::id('classroom');
        $form[Pills::NAMES]['accessPlaces'][A::id('classroom')] = 'Classroom';
        $form[Pills::TYPES]['accessPlaces'][A::id('classroom')] = SessionAccessWords::AREA;

        $this->patch(self::PAGE, $form)->assertRedirect(self::EDIT);

        $this->assertSame(['PATCH '.self::API], $this->changes(), 'The facts and the access are one call, refused whole.');
        $this->assertSame('Bring gloves.', $this->api->callsTo('PATCH', self::API)[0]['body']['note'] ?? null);
        $page = $this->get(self::EDIT)->assertOk();
        $html = (string) $page->getContent();
        $this->assertStringNotContainsString('data-testid="othersSaved"', $html);
        $this->assertStringContainsString('Bring gloves.</textarea>', $html, 'The note typed is kept.');
        $this->assertStringContainsString('name="etag" value="'.e(self::EVENT_TAG).'"', $html, 'The tag is the one the form was sent with.');
        $this->assertMatchesRegularExpression('#<input type="hidden" name="access\[areaIds\]\[\]" value="'.A::id('classroom').'"\s*>#', $html);
        $page->assertSeeInOrder(['value="'.A::id('classroom').'"', 'Classroom: '.$words.'</div>', 'data-testid="eventAccessUnlock"'], false);
    }

    public function test_after_a_refusal_the_frontend_made_the_form_goes_back_with_the_tag_and_the_access_it_was_first_drawn_with(): void
    {
        $this->scriptGeneral();
        $narrowed = self::access();
        $narrowed['areas'] = [$narrowed['areas'][0]];
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::general());
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::general(['etag' => self::TAG_TWO, 'access' => $narrowed]));
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 412, self::refused('changedSinceRead', self::CHANGED_SINCE));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent(), 'eventFactsForm');

        $this->patch(self::PAGE, [...$form, 'note' => 'Bring gloves.', 'access' => [...$form['access'], 'startsBeforeMinutes' => '500']])->assertRedirect(self::EDIT);
        $this->assertSame([], $this->changes(), 'The frontend refuses the window before sending anything.');
        $again = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent(), 'eventFactsForm');
        $this->patch(self::PAGE, [...$again, 'access' => [...$again['access'], 'startsBeforeMinutes' => '30']])->assertRedirect(self::EDIT);

        $this->assertSame(self::EVENT_TAG, $again['etag'], 'The form drawn again carries the tag it was sent with.');
        $this->assertSame($form['access']['drawn'], $again['access']['drawn'], 'And the access as it was first drawn.');
        $this->assertSame(['PATCH /api/v1/sessions/'.self::EVENT], $this->changes());
        $this->assertSame(['note' => 'Bring gloves.'], $this->api->callsTo('PATCH', self::API)[0]['body'], 'The access the person did not change is not sent.');
        $this->assertSame(self::EVENT_TAG, $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT)[0]['headers']['If-Match'] ?? null, 'The second press goes with the first tag, so the change made meanwhile refuses it.');
    }

    public function test_a_window_or_an_unlock_that_cannot_be_sent_makes_no_call(): void
    {
        $this->scriptGeneral();
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::general());
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent(), 'eventFactsForm');
        $form['note'] = 'Bring gloves.';

        $this->patch(self::PAGE, [...$form, 'access' => [...$form['access'], 'startsBeforeMinutes' => '500']])->assertRedirect(self::EDIT);
        $this->patch(self::PAGE, [...$form, 'access' => [...$form['access'], 'unlock' => [A::id('shop') => ['on' => '1', 'hours' => 'two', 'minutes' => '0', 'drawnSeconds' => '9000']]]])->assertRedirect(self::EDIT);

        $this->assertSame([], $this->changes());
    }

    public function test_a_form_that_posts_no_registration_takes_the_one_it_was_drawn_with(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptChoices();
        $this->scriptPlaces();
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['access' => self::access()]));
        $this->api->respond('PATCH', self::API, 200, self::managed(['access' => self::access()]));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent(), 'eventFactsForm');
        $form['access']['startsBeforeMinutes'] = '20';
        unset($form['registration']);

        $this->patch(self::PAGE, $form)->assertSessionHas('admin.done', 'Session saved');

        $this->assertSame(['PATCH '.self::API], $this->changes());
        $this->assertSame(['access'], array_keys((array) $this->api->callsTo('PATCH', self::API)[0]['body']), 'The access alone is sent.');
    }

    public function test_with_script_off_the_access_of_an_event_of_a_run_stays_open_while_another_range_is_chosen(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptChoices();
        $this->scriptPlaces();
        $words = 'Give a shorter note.';
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed([
            'access' => self::access(),
            'recurrence' => ['frequency' => 'weekly', 'interval' => 1, 'byDay' => ['TU'], 'byMonthDay' => [], 'count' => 4, 'until' => null],
            'ranges' => ['thisSession' => ['sessions' => 1, 'people' => 0], 'thisAndFollowing' => ['sessions' => 4, 'people' => 0], 'allSessions' => ['sessions' => 4, 'people' => 0]],
        ]));
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 400, self::refused('invalidArgument', $words, ['note' => $words]));
        $html = (string) $this->get(self::EDIT)->assertOk()->getContent();
        $this->assertFalse(self::element($html, 'fieldset[data-testid="eventAccessGroup"]')->hasAttribute('disabled'), 'This session is chosen at first.');

        $this->patch(self::PAGE, [...self::fieldsOf($html, 'eventFactsForm'), 'note' => 'Bring gloves.', 'range' => 'allSessions'])->assertRedirect(self::EDIT);

        $this->assertFalse(self::element((string) $this->get(self::EDIT)->assertOk()->getContent(), 'fieldset[data-testid="eventAccessGroup"]')->hasAttribute('disabled'), 'The access follows the range.');
    }

    public function test_access_is_drawn_disabled_for_a_person_who_may_not_manage_events(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['access' => self::unlocking()]));

        $html = (string) $this->get(self::EDIT)->assertOk()->getContent();

        $this->assertTrue(self::element($html, 'fieldset[data-testid="eventAccessGroup"]')->hasAttribute('disabled'));
        $this->assertStringContainsString('data-testid="eventAccessNoPermission">'.NoPermission::WORDS.'</div>', $html);
    }

    public function test_a_list_the_person_may_not_see_is_drawn_disabled_and_carried_unchanged(): void
    {
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['access' => self::unlocking()]));
        $this->managing();
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['access' => self::unlocking()]));
        $html = (string) $this->get(self::EDIT)->assertOk()->getContent();
        $this->assertFalse(self::element($html, 'fieldset[data-testid="eventAccessGroup"]')->hasAttribute('disabled'));
        $this->assertTrue(self::element($html, 'button[data-testid="eventAccessPlacesAdd"]')->hasAttribute('disabled'), 'The add control is drawn disabled.');
        $this->assertSame(1, substr_count($html, '-accessPlaces-addWhyOff">'.NoPermission::WORDS.'</div>'));
        $this->assertMatchesRegularExpression('#<input type="hidden" name="access\[areaIds\]\[\]" value="'.A::id('shop').'"\s*>#', $html);
        $form = self::fieldsOf($html, 'eventFactsForm');
        $form['note'] = 'Bring gloves.';

        $this->patch(self::PAGE, $form)->assertSessionHas('admin.done', 'Session saved');

        $this->assertSame(['note' => 'Bring gloves.'], $this->api->callsTo('PATCH', self::API)[0]['body'], 'The places carried as they are send no access.');
    }

    public function test_use_the_programs_access_turned_on_sends_the_programs_and_turned_off_sends_the_sessions_own(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptChoices();
        $this->scriptPlaces();
        $programs = ['areaIds' => [], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []];
        // Its own arrangement differs from the program's, so the switch is drawn off.
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['access' => self::access()]));
        $this->api->fallback('PATCH', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['access' => self::access()]));
        $html = (string) $this->get(self::EDIT)->assertOk()->getContent();
        $form = self::fieldsOf($html, 'eventFactsForm');
        unset($form['access']);

        $this->patch(self::PAGE, [...$form, 'accessFollowsProgram' => '1'])->assertSessionHas('admin.done', 'Session saved');

        $this->assertDoesNotMatchRegularExpression('#name="accessFollowsProgram" value="1"[^>]*checked#', $html, 'Drawn off: the session has its own.');
        $this->assertSame(['access' => $programs], $this->api->callsTo('PATCH', self::API)[0]['body'] ?? null, 'Turned on, the program\'s arrangement as it stands now is sent.');

        // Equal to the program's, it is drawn on; turned off, its rows are the session's own and a change of them is sent.
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['access' => ['areas' => [], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []]]));
        $html = (string) $this->get(self::EDIT)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#name="accessFollowsProgram" value="1"[^>]*checked#', $html, 'Drawn on: the session\'s equals the program\'s.');
        $this->assertStringContainsString('data-testid="eventEditAccess" data-mh-enabled-when="accessFollowsProgram:" disabled', $html, 'While on, its rows are drawn disabled.');
        $this->assertSame(1, preg_match('#name="access\[drawn\]" value="([^"]*)"#', $html, $drawn));
        $off = self::fieldsOf($html, 'eventFactsForm');
        $off['accessFollowsProgram'] = '0';
        $off['access'] = ['sent' => '1', 'drawn' => html_entity_decode($drawn[1] ?? ''), 'startsBeforeMinutes' => '20', 'endsAfterMinutes' => '15', 'instructorFirstAtOutsideDoors' => '1'];

        $this->patch(self::PAGE, $off)->assertSessionHas('admin.done', 'Session saved');

        $this->assertSame(['access' => [...$programs, 'startsBeforeSeconds' => 1200]], $this->api->callsTo('PATCH', self::API)[1]['body'] ?? null, 'Turned off, its own rows are sent where they changed.');
    }

    public function test_for_an_event_of_a_run_access_follows_the_range_chosen_inside_the_facts_call(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptChoices();
        $this->scriptPlaces();
        $session = self::managed([
            'access' => self::access(),
            'recurrence' => ['frequency' => 'weekly', 'interval' => 1, 'byDay' => ['TU'], 'byMonthDay' => [], 'count' => 4, 'until' => null],
            'ranges' => ['thisSession' => ['sessions' => 1, 'people' => 0], 'thisAndFollowing' => ['sessions' => 4, 'people' => 0], 'allSessions' => ['sessions' => 4, 'people' => 0]],
        ]);
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->fallback('PATCH', self::API, 200, $session);

        $html = (string) $this->get(self::EDIT)->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="eventAccessForRange"', $html);
        $group = self::element($html, 'fieldset[data-testid="eventAccessGroup"]');
        $this->assertFalse($group->hasAttribute('data-mh-shown-when'), 'Drawn whatever range is chosen.');
        $this->assertFalse($group->hasAttribute('disabled'));
        $form = self::fieldsOf($html, 'eventFactsForm');
        $form['access']['startsBeforeMinutes'] = '20';

        $this->patch(self::PAGE, [...$form, 'range' => 'thisAndFollowing'])->assertSessionHas('admin.done', 'Session saved');

        $this->assertSame(['PATCH '.self::API], $this->changes());
        $sent = $this->api->callsTo('PATCH', self::API)[0]['body'];
        $this->assertIsArray($sent);
        $this->assertSame(['access', 'range'], array_keys($sent), 'The access alone goes to the range.');
        $this->assertSame('thisAndFollowing', $sent['range']);
        $this->assertSame(1200, $sent['access']['startsBeforeSeconds'] ?? null);
    }

    public function test_the_access_log_draws_an_unlock_of_a_door_as_a_row_tagged_unlocked_until_when(): void
    {
        $this->managing();
        $this->scriptPage();
        $until = self::at('+3 hours');
        $this->api->respond('GET', self::LOG, 200, A::list([
            ['etag' => '"r972d4ecd411272ad2f43148a79800aa1"', ...self::record('unlock', '-5 minutes', true, null, null), 'action' => 'unlock', 'credentialType' => null, 'registrationId' => null, 'session' => ['id' => self::EVENT, 'etag' => '"r8a1b52a83fedf694f8ff3e0f632184b5"', 'name' => 'Safety class one'], 'unlockedUntil' => $until],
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
        $this->api->respond('GET', self::LOG, 200, A::list([
            self::record('first', '-5 minutes', true, null, ['id' => A::id('greta'), 'etag' => '"r199b86691db50e10851561f709a9770c"', 'name' => 'Greta Sample'], null, ['id' => A::id('building'), 'etag' => '"ra0fdaa3b74b0d6aada41b344625edaf1"', 'name' => 'Main building']),
            self::record('second', '-10 minutes', false, 'passNotValidHere', null, ['id' => A::id('laser'), 'etag' => '"rb0eb5993a9fd0881456b65814f43e95e"', 'name' => 'Laser engraver'], null),
        ]));

        $log = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'eventAccessLog');

        $this->assertSame([], $this->api->callsTo('GET', self::LOG), 'The first page comes with the session, as its include.');
        $this->assertSame(2, substr_count($log, 'data-testid="accessLogRow"'));
        $this->assertLessThan(strpos($log, 'Laser engraver'), strpos($log, 'Greta Sample'), 'Newest first, as the server answers.');
        $this->assertMatchesRegularExpression('#data-testid="accessLogWhere"[^>]*>Main building</td>#', $log);
        $this->assertMatchesRegularExpression('#data-testid="accessLogWhere"[^>]*>Laser engraver</td>#', $log, 'A tool is named before an area.');
        $this->assertMatchesRegularExpression('#data-testid="accessLogCredential"[^>]*>Session pass</td>#', $log);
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
        $this->assertStringContainsString(SessionAccessWords::NO_SCANS, $empty);

        $this->api->respond('GET', self::LOG, 200, A::list([self::record('first', '-5 minutes')], 'NextCurs'));
        $this->api->respond('GET', self::LOG, 200, A::list([self::record('second', '-1 day')]));
        $first = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'eventAccessLog');
        $next = self::PAGE.'?'.SessionAccessLog::CURSOR.'=NextCurs';
        $this->assertStringContainsString('href="'.$next.'" rel="next" data-testid="nextPage" data-mh-target="eventAccessLog"', $first);

        $second = InPlace::part((string) $this->get($next, InPlace::read('eventAccessLog'))->assertOk()->getContent(), 'eventAccessLog');
        $this->assertSame(['cursor' => 'NextCurs', 'limit' => '25', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::LOG)[0]['query'], 'A later page is read of the list; the first comes with the session.');
        $this->assertStringContainsString('data-id="'.A::id('second').'"', $second);
    }

    public function test_the_access_log_is_disabled_with_the_kits_sentence_for_an_admin_who_may_not_see_every_registration(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptPage();

        $log = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'eventAccessLog');

        InPlace::assertDisabledIn($log, 'showAccessLog');
        $this->assertStringContainsString(NoPermission::WORDS, $log);
        $this->assertSame([], $this->api->callsTo('GET', self::LOG), 'Nothing is read for an admin who may not see it.');
    }

    public function test_the_access_log_asks_the_admin_to_confirm_it_is_them_only_when_they_ask_for_it(): void
    {
        $this->managing();
        // The session's read holds its access record back until the admin confirms it is them, as the server does.
        $this->scriptPage([], ['includable' => ['accessRecords'], 'includeWaiting' => ['accessRecords']]);
        $this->api->respond('GET', self::LOG, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('GET', self::LOG, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('GET', self::LOG, 200, A::list([self::record('first', '-5 minutes')]));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204);

        $log = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'eventAccessLog');
        $this->assertStringContainsString(SessionAccessWords::CONFIRM_FIRST, $log);
        $this->assertMatchesRegularExpression('#href="'.preg_quote(self::PAGE.'?'.SessionAccessLog::SHOW.'=1#eventAccessLog', '#').'" data-mh-page(="")? data-testid="showAccessLog"#', $log);
        $this->assertCount(0, $this->api->callsTo('POST', '/api/v1/frontendReauthentications'), 'Opening the page asks no dialog.');

        $this->get(self::PAGE.'?'.SessionAccessLog::SHOW.'=1')->assertOk()->assertSee('data-testid="confirmDialog"', false);
        $calls = $this->api->callsTo('POST', '/api/v1/frontendReauthentications');
        $this->assertCount(1, $calls);
        $body = $calls[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame([SessionAccessLog::OPERATION, []], [$body['operationId'], $body['pathParameters']]);
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog);

        $this->post(Reauthentications::PAGE_ANSWER_PATH, [Reauthentications::STATE_FIELD => $dialog['state'], Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])
            ->assertRedirect('/admin/sessions/'.self::EVENT.'?'.SessionAccessLog::SHOW.'=1');
        $this->assertStringContainsString('data-testid="accessLogRow"', InPlace::part((string) $this->get(self::PAGE.'?'.SessionAccessLog::SHOW.'=1')->assertOk()->getContent(), 'eventAccessLog'));
    }

    /**
     * Sign in an admin who manages sessions and sees every registration, with any more permissions.
     *
     * @param  PermissionKey  ...$more  The permissions beside.
     */
    private function managing(PermissionKey ...$more): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionPurchaseView, PermissionKey::EventsRegistrationView, PermissionKey::EventsSessionWaitlistEntryView, ...$more);
    }

    /**
     * Script the session's page for every read: a draft class people register for here, nobody registered,
     * no seat held and nobody waiting.
     *
     * @param  array<string, mixed>  $managed  Fields of the managed answer in place of the defaults.
     * @param  array<string, mixed>  $session  Fields of its calendar part in place of the defaults.
     */
    private function scriptPage(array $managed = [], array $session = []): void
    {
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed($managed, $session));
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/registrations', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/purchases', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/waitlistEntries', 200, A::list([]));
    }

    /**
     * What a form drawn in a page sends as it stands: every field it holds that is not disabled, a box
     * only where ticked, a select's chosen option, a text area's text, read from the page as the browser
     * reads it.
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
        foreach ($form->querySelectorAll('input, select, textarea') as $field) {
            $type = $field->getAttribute('type') ?? 'text';
            if (! $field->hasAttribute('name') || $field->hasAttribute('disabled') || $field->closest('fieldset[disabled]') !== null || $type === 'file' || $type === 'submit'
                || (in_array($type, ['checkbox', 'radio'], true) && ! $field->hasAttribute('checked'))) {
                continue;
            }
            $value = match ($field->tagName) {
                'TEXTAREA' => (string) $field->textContent,
                'SELECT' => (string) (($field->querySelector('option[selected]') ?? $field->querySelector('option'))?->getAttribute('value') ?? ''),
                default => (string) ($field->getAttribute('value') ?? ''),
            };
            $pairs[] = rawurlencode((string) $field->getAttribute('name')).'='.rawurlencode($value);
        }
        parse_str(implode('&', $pairs), $fields);

        /** @var array<string, mixed> $fields Each field by its name, nested as PHP reads a form. */
        return $fields;
    }

    /**
     * The one element of a page that a selector finds.
     *
     * @param  string  $html  The page.
     * @param  string  $selector  The selector.
     */
    private static function element(string $html, string $selector): Element
    {
        $element = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector($selector);
        self::assertNotNull($element, 'The page draws '.$selector.'.');

        return $element;
    }

    /**
     * A session of an Event program as readSession answers it, with the access {@see access()} gives.
     *
     * @param  array<string, mixed>  $managed  Fields of the managed answer over these.
     * @return array<string, mixed>
     */
    private static function general(array $managed = []): array
    {
        return self::managed(['access' => self::access(), ...$managed],
            ['type' => 'event', 'program' => ['id' => 'EventPro', 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening'], 'title' => 'Open evening']);
    }

    /**
     * Sign in an admin who manages sessions and sees the areas and tools, and script the choices and the
     * places a session's form offers.
     */
    private function scriptGeneral(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptChoices();
        $this->scriptPlaces();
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
            PlaceScreensTest::tool('saw', 'Track saw'),
            PlaceScreensTest::tool('laser', 'Laser engraver'),
            PlaceScreensTest::tool('drill', 'Drill'),
        ]));
    }

    /**
     * A session's access as the server answers it: two areas, a tool that waits and one that does not, a
     * window of half an hour before and a minute after, and outside doors on the pass alone.
     *
     * @return array<string, mixed>
     */
    private static function access(): array
    {
        return [
            'areas' => [['id' => A::id('building'), 'etag' => '"ra0fdaa3b74b0d6aada41b344625edaf1"', 'name' => 'Main building'], ['id' => A::id('shop'), 'etag' => '"r2ab19db152729b0e520bd381759974c8"', 'name' => 'Wood shop']],
            'tools' => [['tool' => ['id' => A::id('laser'), 'etag' => '"rb0eb5993a9fd0881456b65814f43e95e"', 'name' => 'Laser engraver'], 'instructorFirst' => true, 'unlockSeconds' => null], ['tool' => ['id' => A::id('saw'), 'etag' => '"rdb2b50b9c4fde98d087b000a9b0fb151"', 'name' => 'Track saw'], 'instructorFirst' => false, 'unlockSeconds' => null]],
            'startsBeforeSeconds' => 1800,
            'endsAfterSeconds' => 60,
            'instructorFirstAtOutsideDoors' => false,
            'unlockAreas' => [],
        ];
    }

    /**
     * A session's access as {@see access()} gives it, with the wood shop kept unlocked.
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
     * A scan of a session pass as listSessionAccessRecords answers it.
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
    private static function record(string $word, string $ago, bool $allowed = true, ?string $reason = null, ?array $person = ['id' => 'PersPe01', 'etag' => '"r1b06bce8e58d8d3af975135e2852ad40"', 'name' => 'Greta Sample'], ?array $tool = null, ?array $area = ['id' => 'AreaArea', 'etag' => '"r583219be29a23f98b9a66ee483107241"', 'name' => 'Main building']): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r514a3527f3e29466d1631dde9e0c07cd"',
            'checkedAt' => self::at($ago),
            'action' => 'start',
            'allowed' => $allowed,
            'reason' => $reason,
            'agreementsNotAsked' => false,
            'credentialType' => 'sessionPass',
            'person' => $person,
            'tool' => $tool,
            'area' => $area,
            'hardware' => ['id' => A::id('reader'), 'etag' => '"rd0549e97ad831df27b442c27abe9df42"', 'name' => 'Sample reader'],
            'registrationId' => A::id('registration'),
            'ruleRefusal' => null,
            'session' => null,
            'unlockedUntil' => null,
            'unlockedBy' => null,
            'unlockedByIntegrationKey' => null,
        ];
    }
}
