<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Events\EventAccessLog;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\EventAccessWords;
use App\Support\Admin\Events\EventWords;
use App\Support\Admin\SeveralCallSave;
use App\Support\Kit\NoPermission;
use App\Support\Kit\Pills;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Http\UploadedFile;
use Tests\Feature\Admin\PlaceScreensTest;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * What a registration lets its holder into, on an event's admin page (docs/design.md EVT-34, EVT-37, EVT-39):
 * the Access card drawn from the server's answer with no press of its own; the Access group of the event's
 * Edit, drawn from the event while people register here, sent whole only where it changed, inside the facts'
 * call, after the tax class and before the picture, each call with the tag the one before answered; the
 * access refused after an earlier call saved; the group disabled without the event's permission, a list the
 * person may not see carried unchanged, and the group following the range chosen for an event of a run; and
 * the Access log of who came in on the class's passes and each unlock. The behaviour of each field of the group is the shared
 * partial's, held by the course form's tests.
 */
final class EventAccessScreensTest extends EventsScreenTestCase
{
    /** The event's page. */
    private const string PAGE = 'http://localhost/admin/events/'.self::EVENT;

    /** The event's Edit. */
    private const string EDIT = self::PAGE;

    /** The event's tag as the first call of a save answers it. */
    private const string TAG_ONE = '"r0b1c2d3e4f5061728394a5b6c7d8e9f0"';

    /** The event's tag as the second call of a save answers it. */
    private const string TAG_TWO = '"r9e8d7c6b5a49382716051f2e3d4c5b6a"';

    /** The API's path of the event, whose change carries its access. */
    private const string API = '/api/v1/events/'.self::EVENT;

    /** The API's path of the event's access record. */
    private const string LOG = '/api/v1/events/'.self::EVENT.'/accessRecords';

    public function test_the_section_access_draws_the_places_as_one_line_of_pills_and_the_window(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptPage(['access' => self::access()]);

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $section = (string) HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById('eventAccessSection')?->outerHTML;

        $this->assertStringContainsString('data-testid="eventEditAccess"', $section);
        $this->assertStringContainsString('Main building', $section);
        $this->assertStringContainsString('Laser engraver', $section);
        $this->assertStringContainsString('<legend class="form-label">'.EventAccessWords::LINE.'</legend>', $section);
        $this->assertStringContainsString('src="/assets/pillsField.js?v=', $html);
        $this->assertStringContainsString('data-mh-shown-when="registration:here"', $section, 'Its fields stand while people register here.');
        $this->assertStringContainsString('href="#eventAccessSection"', $html, 'The head links to it.');
    }

    public function test_the_section_draws_the_window_each_tools_wait_and_the_outside_doors_from_the_answer(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptChoices();
        $this->scriptPlaces();
        $this->scriptPage(['access' => self::access()]);

        $section = (string) HTMLDocument::createFromString((string) $this->get(self::PAGE)->assertOk()->getContent(), LIBXML_NOERROR)->getElementById('eventAccessSection')?->outerHTML;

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

        $section = (string) HTMLDocument::createFromString((string) $this->get(self::PAGE)->assertOk()->getContent(), LIBXML_NOERROR)->getElementById('eventAccessSection')?->outerHTML;

        $this->assertDoesNotMatchRegularExpression('#name="access\[(areaIds\]\[\]|tools\]\[[^\]]+\]\[on\])" value="[^"]*" checked#', $section, 'No door and no tool is ticked.');
        $this->assertStringContainsString('name="access[startsBeforeMinutes]" value="15"', $section);
        $this->assertStringContainsString('name="access[endsAfterMinutes]" value="15"', $section);
        $this->assertMatchesRegularExpression('#name="access\[instructorFirstAtOutsideDoors\]"[^>]*checked#', $section, 'Outside doors wait for an instructor.');

        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['access' => self::access()], ['registration' => 'none']));
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="eventEditAccess" data-mh-shown-when="registration:here" hidden>', $html, 'Its fields stand only while people register here, and the event is drawn registering nowhere.');
        $this->assertStringNotContainsString('data-testid="eventAccessLog"', $html);
    }

    public function test_a_canceled_events_access_is_drawn_closed_and_the_old_form_is_gone(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptPage(['state' => 'canceled', 'publishedAt' => self::at('-1 day'), 'access' => self::access()], ['cancellation' => ['canceledAt' => self::at('-1 minute'), 'reason' => 'Ill.']]);

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringContainsString('<fieldset disabled data-testid="eventAccessGroup">', $html, 'Its group is closed with every other of a canceled event.');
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
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['access' => self::unlocking()]));
        $this->scriptPlaces();

        $page = $this->get(self::EDIT)->assertOk();

        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['data-testid="pricesAndSeats"', 'data-testid="eventEditAccess" data-mh-shown-when="registration:here">', '<legend class="form-label">'.EventAccessWords::LINE.'</legend>', 'data-testid="listingChoices"'], false);
        $group = self::element($html, 'fieldset[data-testid="eventAccessGroup"]');
        $this->assertFalse($group->hasAttribute('disabled'));
        $this->assertFalse($group->hasAttribute('data-mh-shown-when'), 'An event of no run asks no range.');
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
        $this->assertStringContainsString('[minutes]" value="31"', $building, 'A door not set starts at the first meeting\'s window: 30 minutes, 2 hours and 1 minute.');
    }

    public function test_save_sends_only_what_changed_in_order_each_with_the_tag_the_call_before_answered(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView);
        $this->scriptChoices();
        $this->scriptPlaces();
        $this->api->fallback('GET', '/api/v1/taxTable', 200, ['etag' => '"r73e8661eea2183031dfa7df421bf88ec"', 'classes' => [B::taxClass(), B::taxClass(['key' => 'supplies', 'name' => 'Supplies', 'taxed' => true])], 'lineTypes' => []]);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent(), 'eventFactsForm');

        $this->patch(self::PAGE, $form)->assertSessionHas('admin.done', 'Nothing changed');
        $this->assertSame([], $this->changes(), 'A form left as drawn sends nothing, its access among it.');

        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 200, self::general(['etag' => self::TAG_ONE]));
        $this->api->respond('PATCH', self::API, 200, self::general(['etag' => self::TAG_TWO]));
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/picture', 200, self::general());
        $form['taxClasses']['classSeat'] = 'supplies';
        $form['advisedBy'] = 'The accountant';
        $form['note'] = 'Bring gloves.';
        $form['access']['startsBeforeMinutes'] = '20';
        $form['picture'] = UploadedFile::fake()->createWithContent('picture.png', "\x89PNG\r\n\x1a\npicture");

        $this->patch(self::PAGE, $form)->assertRedirect(self::PAGE)->assertSessionHas('admin.done', 'Event saved');

        $this->assertSame(['PUT /api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 'PATCH '.self::API, 'PUT /api/v1/events/'.self::EVENT.'/picture'], $this->changes(), 'The access goes inside the facts\' call.');
        $tags = array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET')));
        $this->assertSame([self::EVENT_TAG, self::TAG_ONE, self::TAG_TWO], $tags, 'Each call goes with the tag the one before answered.');
        $this->assertSame(['note' => 'Bring gloves.', 'access' => [
            'areaIds' => [A::id('building'), A::id('shop')],
            'tools' => [['toolId' => A::id('laser'), 'instructorFirst' => true], ['toolId' => A::id('saw'), 'instructorFirst' => false]],
            'startsBeforeSeconds' => 1200,
            'endsAfterSeconds' => 60,
            'instructorFirstAtOutsideDoors' => false,
            'unlockAreas' => [],
        ]], $this->api->callsTo('PATCH', self::API)[0]['body'], 'The access is sent whole, the window left as drawn to the second.');
    }

    public function test_the_access_refused_after_an_earlier_call_saved_keeps_what_was_typed_at_its_door_and_says_the_other_changes_were_saved(): void
    {
        $this->scriptGeneral();
        $words = 'Choose areas you can see.';
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general(['etag' => self::TAG_ONE, 'taxClasses' => self::bothSupplies()]));
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 200, self::general(['etag' => self::TAG_ONE]));
        $this->api->respond('PATCH', self::API, 422, self::refused('unknownReference', $words, ['access.areaIds.2' => $words]));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent(), 'eventFactsForm');
        $form['taxClasses']['classSeat'] = 'supplies';
        $form['advisedBy'] = 'The accountant';
        $form['note'] = 'Bring gloves.';
        $form['access']['areaIds'][] = A::id('classroom');
        $form[Pills::NAMES]['accessPlaces'][A::id('classroom')] = 'Classroom';
        $form[Pills::TYPES]['accessPlaces'][A::id('classroom')] = EventAccessWords::AREA;

        $this->patch(self::PAGE, $form)->assertRedirect(self::EDIT);

        $this->assertSame(self::TAG_ONE, $this->api->callsTo('PATCH', self::API)[0]['headers']['If-Match'] ?? null);
        $page = $this->get(self::EDIT)->assertOk();
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['data-testid="othersSaved">'.SeveralCallSave::OTHERS_SAVED.'</div>', 'Bring gloves.</textarea>'], false);
        $this->assertMatchesRegularExpression('#<input type="hidden" name="access\[areaIds\]\[\]" value="'.A::id('classroom').'"\s*>#', $html, 'The access is drawn as it was typed.');
        $page->assertSeeInOrder(['value="'.A::id('classroom').'"', 'Classroom: '.$words.'</div>'], false);
        $this->assertStringContainsString('name="etag" value="'.e(self::TAG_ONE).'"', $html);
    }

    public function test_a_call_refused_after_an_earlier_one_saved_keeps_what_was_typed_where_a_call_was_still_to_come(): void
    {
        $this->scriptGeneral();
        $words = 'Give a shorter title.';
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general(['etag' => self::TAG_ONE, 'taxClasses' => self::bothSupplies()]));
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 200, self::general(['etag' => self::TAG_ONE]));
        $this->api->respond('PATCH', self::API, 400, self::refused('invalidArgument', $words, ['title' => $words]));
        $this->api->respond('PATCH', self::API, 200, self::general(['etag' => self::TAG_TWO]));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent(), 'eventFactsForm');
        $form['taxClasses']['classSeat'] = 'supplies';
        $form['advisedBy'] = 'The accountant';
        $form['title'] = 'Open evening for everyone';
        $form['access']['areaIds'] = [A::id('building')];
        unset($form[Pills::NAMES]['accessPlaces'][A::id('shop')], $form[Pills::TYPES]['accessPlaces'][A::id('shop')]);
        $form['picture'] = UploadedFile::fake()->createWithContent('picture.png', "\x89PNG\r\n\x1a\npicture");

        $this->patch(self::PAGE, $form)->assertRedirect(self::EDIT);

        $this->assertSame(['PUT /api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 'PATCH '.self::API], $this->changes(), 'The picture still to come is not sent.');
        $page = $this->get(self::EDIT)->assertOk();
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['data-testid="othersSaved">'.SeveralCallSave::SOME_SAVED.'</div>', 'value="Open evening for everyone"', $words], false);
        $page->assertSee(EventWords::PICTURE_AGAIN);
        $this->assertStringNotContainsString('name="access[areaIds][]" value="'.A::id('shop').'"', $html, 'The door removed is still removed.');
        $this->assertStringContainsString('name="etag" value="'.e(self::TAG_ONE).'"', $html, 'The tag is the event\'s as it now stands.');

        $before = count($this->changes());
        $this->patch(self::PAGE, [...self::fieldsOf($html, 'eventFactsForm'), 'title' => 'Open evening for all'])->assertSessionHas('admin.done', 'Event saved');

        $this->assertSame(['PATCH '.self::API], array_slice($this->changes(), $before), 'A second press sends only what still differs.');
        $this->assertSame(self::TAG_ONE, $this->api->callsTo('PATCH', self::API)[1]['headers']['If-Match'] ?? null);
        $sent = $this->api->callsTo('PATCH', self::API)[1]['body'];
        $this->assertIsArray($sent);
        $this->assertSame('Open evening for all', $sent['title'] ?? null);
        $this->assertSame([A::id('building')], $sent['access']['areaIds'] ?? null, 'The access goes with the facts.');
    }

    public function test_a_tax_line_refused_after_an_earlier_line_saved_keeps_what_was_typed_and_sends_nothing_after_it(): void
    {
        $this->scriptGeneral();
        $words = 'Choose a tax class that exists.';
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general(['etag' => self::TAG_ONE, 'taxClasses' => self::bothSupplies()]));
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 200, self::general(['etag' => self::TAG_ONE]));
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass', 422, self::refused('unknownReference', $words, ['taxClassKey' => $words]));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent(), 'eventFactsForm');
        $form['taxClasses'] = ['classSeat' => 'supplies', 'materialsFee' => 'goods'];
        $form['advisedBy'] = 'The accountant';
        $form['note'] = 'Bring gloves.';

        $this->patch(self::PAGE, $form)->assertRedirect(self::EDIT);

        $this->assertSame(['PUT /api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 'PUT /api/v1/events/'.self::EVENT.'/lineTypes/materialsFee/taxClass'], $this->changes());
        $this->get(self::EDIT)->assertOk()->assertSeeInOrder(['data-testid="othersSaved">'.SeveralCallSave::SOME_SAVED.'</div>', 'Bring gloves.</textarea>', $words], false);
    }

    public function test_a_stale_tag_after_an_earlier_call_saved_draws_the_form_from_the_event_with_its_tag_as_it_now_stands(): void
    {
        $this->scriptGeneral();
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general(['etag' => self::TAG_TWO, 'taxClasses' => self::bothSupplies()]));
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 200, self::general(['etag' => self::TAG_ONE]));
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 412, self::refused('changedSinceRead', self::CHANGED_SINCE));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent(), 'eventFactsForm');
        $form['taxClasses']['classSeat'] = 'supplies';
        $form['advisedBy'] = 'The accountant';
        $form['note'] = 'Bring gloves.';
        $form['access']['areaIds'] = [A::id('building')];
        unset($form[Pills::NAMES]['accessPlaces'][A::id('shop')], $form[Pills::TYPES]['accessPlaces'][A::id('shop')]);
        $form['picture'] = UploadedFile::fake()->createWithContent('picture.png', "\x89PNG\r\n\x1a\npicture");

        $this->patch(self::PAGE, $form)->assertRedirect(self::EDIT);

        $this->assertSame(['PUT /api/v1/events/'.self::EVENT.'/lineTypes/classSeat/taxClass', 'PATCH /api/v1/events/'.self::EVENT], $this->changes(), 'The picture still to come is not sent.');
        $this->assertSame([A::id('building')], $this->api->callsTo('PATCH', self::API)[0]['body']['access']['areaIds'] ?? null, 'The access went inside the refused call.');
        $page = $this->get(self::EDIT)->assertOk();
        $html = (string) $page->getContent();
        $page->assertSeeInOrder([self::CHANGED_SINCE, 'data-testid="othersSaved">'.SeveralCallSave::SOME_SAVED_STALE.'</div>'], false);
        $this->assertStringNotContainsString('Bring gloves.', $html, 'What was typed against the old version is not drawn.');
        $this->assertMatchesRegularExpression('#<input type="hidden" name="access\[areaIds\]\[\]" value="'.A::id('shop').'"\s*>#', $html);
        $this->assertStringContainsString('name="etag" value="'.e(self::TAG_TWO).'"', $html, 'The form carries the tag of the event as it now stands.');
    }

    public function test_a_refusal_with_nothing_saved_keeps_the_typed_access_and_draws_a_place_at_fault_at_its_door(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptChoices();
        $this->scriptPlaces();
        $words = 'Choose areas you can see.';
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['access' => self::access()]));
        $this->api->respond('PATCH', self::API, 422, self::refused('unknownReference', $words, ['access.areaIds.2' => $words]));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent(), 'eventFactsForm');
        $form['note'] = 'Bring gloves.';
        $form['access']['areaIds'][] = A::id('classroom');
        $form[Pills::NAMES]['accessPlaces'][A::id('classroom')] = 'Classroom';
        $form[Pills::TYPES]['accessPlaces'][A::id('classroom')] = EventAccessWords::AREA;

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
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::general(['etag' => self::TAG_TWO, 'access' => $narrowed]));
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 412, self::refused('changedSinceRead', self::CHANGED_SINCE));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent(), 'eventFactsForm');

        $this->patch(self::PAGE, [...$form, 'note' => 'Bring gloves.', 'access' => [...$form['access'], 'startsBeforeMinutes' => '500']])->assertRedirect(self::EDIT);
        $this->assertSame([], $this->changes(), 'The frontend refuses the window before sending anything.');
        $again = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent(), 'eventFactsForm');
        $this->patch(self::PAGE, [...$again, 'access' => [...$again['access'], 'startsBeforeMinutes' => '30']])->assertRedirect(self::EDIT);

        $this->assertSame(self::EVENT_TAG, $again['etag'], 'The form drawn again carries the tag it was sent with.');
        $this->assertSame($form['access']['drawn'], $again['access']['drawn'], 'And the access as it was first drawn.');
        $this->assertSame(['PATCH /api/v1/events/'.self::EVENT], $this->changes());
        $this->assertSame(['note' => 'Bring gloves.'], $this->api->callsTo('PATCH', self::API)[0]['body'], 'The access the person did not change is not sent.');
        $this->assertSame(self::EVENT_TAG, $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT)[0]['headers']['If-Match'] ?? null, 'The second press goes with the first tag, so the change made meanwhile refuses it.');
    }

    public function test_a_window_or_an_unlock_that_cannot_be_sent_makes_no_call_the_tax_class_included(): void
    {
        $this->scriptGeneral();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent(), 'eventFactsForm');
        $form['taxClasses']['classSeat'] = 'supplies';
        $form['advisedBy'] = 'The accountant';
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
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['access' => self::access()]));
        $this->api->respond('PATCH', self::API, 200, self::managed(['access' => self::access()]));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent(), 'eventFactsForm');
        $form['access']['startsBeforeMinutes'] = '20';
        unset($form['registration']);

        $this->patch(self::PAGE, $form)->assertSessionHas('admin.done', 'Event saved');

        $this->assertSame(['PATCH '.self::API], $this->changes());
        $this->assertSame(['access'], array_keys((array) $this->api->callsTo('PATCH', self::API)[0]['body']), 'The access alone is sent.');
    }

    public function test_a_picture_chosen_is_asked_for_again_after_the_access_is_refused(): void
    {
        $this->scriptGeneral();
        $words = 'Give a whole number of minutes from 0 to 120.';
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::general());
        $this->api->respond('PATCH', self::API, 400, self::refused('invalidArgument', $words, ['access.startsBeforeSeconds' => $words]));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent(), 'eventFactsForm');
        $form['access']['startsBeforeMinutes'] = '20';
        $form['picture'] = UploadedFile::fake()->createWithContent('picture.png', "\x89PNG\r\n\x1a\npicture");

        $this->patch(self::PAGE, $form)->assertRedirect(self::EDIT);

        $this->assertSame(['PATCH '.self::API], $this->changes(), 'The picture is not sent.');
        $this->get(self::EDIT)->assertOk()->assertSee(EventWords::PICTURE_AGAIN);
    }

    public function test_with_script_off_the_access_of_an_event_of_a_run_stays_open_while_another_range_is_chosen(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptChoices();
        $this->scriptPlaces();
        $words = 'Give a shorter note.';
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::managed([
            'access' => self::access(),
            'recurrence' => ['frequency' => 'weekly', 'interval' => 1, 'byDay' => ['TU'], 'byMonthDay' => [], 'count' => 4, 'until' => null],
            'ranges' => ['thisEvent' => ['events' => 1, 'people' => 0], 'thisAndFollowing' => ['events' => 4, 'people' => 0], 'allEvents' => ['events' => 4, 'people' => 0]],
        ]));
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 400, self::refused('invalidArgument', $words, ['note' => $words]));
        $html = (string) $this->get(self::EDIT)->assertOk()->getContent();
        $this->assertFalse(self::element($html, 'fieldset[data-testid="eventAccessGroup"]')->hasAttribute('disabled'), 'This event is chosen at first.');

        $this->patch(self::PAGE, [...self::fieldsOf($html, 'eventFactsForm'), 'note' => 'Bring gloves.', 'range' => 'allEvents'])->assertRedirect(self::EDIT);

        $this->assertFalse(self::element((string) $this->get(self::EDIT)->assertOk()->getContent(), 'fieldset[data-testid="eventAccessGroup"]')->hasAttribute('disabled'), 'The access follows the range.');
    }

    public function test_access_is_drawn_disabled_for_a_person_who_may_not_manage_events(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['access' => self::unlocking()]));

        $html = (string) $this->get(self::EDIT)->assertOk()->getContent();

        $this->assertTrue(self::element($html, 'fieldset[data-testid="eventAccessGroup"]')->hasAttribute('disabled'));
        $this->assertStringContainsString('data-testid="eventAccessNoPermission">'.NoPermission::WORDS.'</div>', $html);
    }

    public function test_a_list_the_person_may_not_see_is_drawn_disabled_and_carried_unchanged(): void
    {
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['access' => self::unlocking()]));
        $this->managing();
        $this->api->respond('PATCH', '/api/v1/events/'.self::EVENT, 200, self::managed(['access' => self::unlocking()]));
        $html = (string) $this->get(self::EDIT)->assertOk()->getContent();
        $this->assertFalse(self::element($html, 'fieldset[data-testid="eventAccessGroup"]')->hasAttribute('disabled'));
        $this->assertTrue(self::element($html, 'button[data-testid="eventAccessPlacesAdd"]')->hasAttribute('disabled'), 'The add control is drawn disabled.');
        $this->assertSame(1, substr_count($html, '-accessPlaces-addWhyOff">'.NoPermission::WORDS.'</div>'));
        $this->assertMatchesRegularExpression('#<input type="hidden" name="access\[areaIds\]\[\]" value="'.A::id('shop').'"\s*>#', $html);
        $form = self::fieldsOf($html, 'eventFactsForm');
        $form['note'] = 'Bring gloves.';

        $this->patch(self::PAGE, $form)->assertSessionHas('admin.done', 'Event saved');

        $this->assertSame(['note' => 'Bring gloves.'], $this->api->callsTo('PATCH', self::API)[0]['body'], 'The places carried as they are send no access.');
    }

    public function test_access_is_sent_only_while_people_register_here(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptChoices();
        $this->scriptPlaces();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['access' => self::access()]));
        $this->api->fallback('PATCH', '/api/v1/events/'.self::EVENT, 200, self::managed(['access' => self::access()], ['registration' => 'none']));
        $form = self::fieldsOf((string) $this->get(self::EDIT)->assertOk()->getContent(), 'eventFactsForm');
        $form['access']['startsBeforeMinutes'] = '20';

        $this->patch(self::PAGE, [...$form, 'registration' => 'none'])->assertSessionHas('admin.done', 'Event saved');

        $this->assertSame(['PATCH /api/v1/events/'.self::EVENT], $this->changes());
        $this->assertSame(['registration' => 'none'], $this->api->callsTo('PATCH', self::API)[0]['body'], 'No access is sent.');
    }

    public function test_for_an_event_of_a_run_access_follows_the_range_chosen_inside_the_facts_call(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptChoices();
        $this->scriptPlaces();
        $event = self::managed([
            'access' => self::access(),
            'recurrence' => ['frequency' => 'weekly', 'interval' => 1, 'byDay' => ['TU'], 'byMonthDay' => [], 'count' => 4, 'until' => null],
            'ranges' => ['thisEvent' => ['events' => 1, 'people' => 0], 'thisAndFollowing' => ['events' => 4, 'people' => 0], 'allEvents' => ['events' => 4, 'people' => 0]],
        ]);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->fallback('PATCH', self::API, 200, $event);

        $html = (string) $this->get(self::EDIT)->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="eventAccessForRange"', $html);
        $group = self::element($html, 'fieldset[data-testid="eventAccessGroup"]');
        $this->assertFalse($group->hasAttribute('data-mh-shown-when'), 'Drawn whatever range is chosen.');
        $this->assertFalse($group->hasAttribute('disabled'));
        $form = self::fieldsOf($html, 'eventFactsForm');
        $form['access']['startsBeforeMinutes'] = '20';

        $this->patch(self::PAGE, [...$form, 'range' => 'thisAndFollowing'])->assertSessionHas('admin.done', 'Event saved');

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
            ['etag' => '"r972d4ecd411272ad2f43148a79800aa1"', ...self::record('unlock', '-5 minutes', true, null, null), 'action' => 'unlock', 'credentialType' => null, 'eventRegistrationId' => null, 'event' => ['id' => self::EVENT, 'etag' => '"r8a1b52a83fedf694f8ff3e0f632184b5"', 'name' => 'Safety class one'], 'unlockedUntil' => $until],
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

        $this->assertSame(['limit' => '25', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::LOG)[0]['query']);
        $this->assertSame(2, substr_count($log, 'data-testid="accessLogRow"'));
        $this->assertLessThan(strpos($log, 'Laser engraver'), strpos($log, 'Greta Sample'), 'Newest first, as the server answers.');
        $this->assertMatchesRegularExpression('#data-testid="accessLogWhere"[^>]*>Main building</td>#', $log);
        $this->assertMatchesRegularExpression('#data-testid="accessLogWhere"[^>]*>Laser engraver</td>#', $log, 'A tool is named before an area.');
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

        $this->api->respond('GET', self::LOG, 200, A::list([self::record('first', '-5 minutes')], 'NextCursorNextCursor01'));
        $this->api->respond('GET', self::LOG, 200, A::list([self::record('second', '-1 day')]));
        $first = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'eventAccessLog');
        $next = self::PAGE.'?'.EventAccessLog::CURSOR.'=NextCursorNextCursor01';
        $this->assertStringContainsString('href="'.$next.'" rel="next" data-testid="nextPage" data-mh-target="eventAccessLog"', $first);

        $second = InPlace::part((string) $this->get($next, InPlace::read('eventAccessLog'))->assertOk()->getContent(), 'eventAccessLog');
        $this->assertSame(['cursor' => 'NextCursorNextCursor01', 'limit' => '25', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::LOG)[2]['query']);
        $this->assertStringContainsString('data-id="'.A::id('second').'"', $second);
    }

    public function test_the_access_log_is_disabled_with_the_kits_sentence_for_an_admin_who_may_not_see_every_registration(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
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
        $this->api->respond('GET', self::LOG, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('GET', self::LOG, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('GET', self::LOG, 200, A::list([self::record('first', '-5 minutes')]));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204);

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
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventWaitlistEntryView, ...$more);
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
     * A general event as readEvent answers it, with the access {@see access()} gives and its materials fee
     * set apart in a taxed class.
     *
     * @param  array<string, mixed>  $managed  Fields of the managed answer over these.
     * @return array<string, mixed>
     */
    private static function general(array $managed = []): array
    {
        return self::managed(['access' => self::access(), 'taxClasses' => [['lineType' => 'materialsFee', 'taxClassKey' => 'supplies']], ...$managed],
            ['type' => 'generalEvent', 'course' => null, 'title' => 'Open evening']);
    }

    /**
     * Sign in an admin who manages events, sees the areas and tools and manages the tax table, and script
     * the choices, the places and the tax classes a general event's form offers: Goods and Supplies.
     */
    private function scriptGeneral(): void
    {
        $this->managing(PermissionKey::AccessAreaView, PermissionKey::AccessToolView, PermissionKey::MoneyTaxClassEdit, PermissionKey::MoneyTaxTableView);
        $this->scriptChoices();
        $this->scriptPlaces();
        $this->api->fallback('GET', '/api/v1/taxTable', 200, ['etag' => '"r73e8661eea2183031dfa7df421bf88ec"', 'classes' => [B::taxClass(), B::taxClass(['key' => 'supplies', 'name' => 'Supplies', 'taxed' => true])], 'lineTypes' => []]);
    }

    /**
     * A general event's tax classes once its seat is set apart in Supplies beside its materials fee.
     *
     * @return list<array<string, string>>
     */
    private static function bothSupplies(): array
    {
        return [['lineType' => 'classSeat', 'taxClassKey' => 'supplies'], ['lineType' => 'materialsFee', 'taxClassKey' => 'supplies']];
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
     * An event's access as the server answers it: two areas, a tool that waits and one that does not, a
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
            'agreementsNotAsked' => false,
            'credentialType' => 'classPass',
            'person' => $person,
            'tool' => $tool,
            'area' => $area,
            'hardware' => ['id' => A::id('reader'), 'etag' => '"rd0549e97ad831df27b442c27abe9df42"', 'name' => 'Sample reader'],
            'eventRegistrationId' => A::id('registration'),
            'ruleRefusal' => null,
            'event' => null,
            'unlockedUntil' => null,
            'unlockedBy' => null,
            'unlockedByIntegrationKey' => null,
        ];
    }
}
