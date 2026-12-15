<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Middleware\RespondToModal;
use App\Support\Admin\SessionAccessWords;
use App\Support\Kit\NoPermission;
use Tests\Feature\Admin\Sessions\SessionsScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\PricingLevelAnswers;

/**
 * What a class's registrations open, on the program form (docs/design.md EVT-34, R392): the fieldset Access
 * after the prices, on create and on edit, sent whole as `access`. A new program left as it starts sends no
 * door, no tool, 15 minutes either side and outside doors waiting; a change sends it only where it differs
 * from what the page drew; a list the admin may not see is drawn disabled and its places are kept; a door
 * not kept unlocked yet starts at the window around the program's length, or at the limit.
 */
final class ProgramAccessFieldsTest extends AdminScreenTestCase
{
    /** The header the modal's script sends. */
    private const array FROM_MODAL = [RespondToModal::HEADER => '1'];

    /** The program these tests change. */
    private const string PROGRAM = 'ProgramProgramProgramCo01';

    public function test_a_new_program_draws_access_after_the_prices_as_it_starts_and_sends_it_whole(): void
    {
        $this->managePrograms(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptPlaces();
        $this->api->respond('POST', '/api/v1/programs', 201, self::program());

        $html = (string) $this->get('/admin/programs/new', self::FROM_MODAL)->assertOk()->getContent();

        $this->assertLessThan(strpos($html, 'data-testid="eventAccessFields"'), strpos($html, '<legend class="form-label">Prices'), 'Access stands after the prices.');
        $this->assertStringContainsString('name="access[startsBeforeMinutes]" value="15"', $html);
        $this->assertStringContainsString('name="access[endsAfterMinutes]" value="15"', $html);
        $this->assertMatchesRegularExpression('#name="access\[instructorFirstAtOutsideDoors\]" value="1" checked#', $html);
        $this->assertMatchesRegularExpression('#data-testid="eventAccessPlaces"\s*>\s*<legend class="form-label">'.SessionAccessWords::LINE.'</legend>.*?data-mh-pills-none\s*>None</p>#s', $html, 'No place is set: the line reads None.');
        $this->assertStringContainsString('data-mh-combobox-source="http://localhost/admin/picks/places"', $html);
        $this->assertStringContainsString('data-mh-pills-shown="accessPlaces" data-testid="eventAccessWindow"', $html, 'The minutes follow the line.');
        $this->assertStringNotContainsString('name="access[drawn]"', $html, 'A new program carries nothing drawn.');

        $this->post('/admin/programs', ['type' => 'class', 'name' => 'Safety class one', 'currency' => 'USD', 'idempotencyKey' => str_repeat('k', 20),
            'access' => ['sent' => '1', 'startsBeforeMinutes' => '15', 'endsAfterMinutes' => '15', 'instructorFirstAtOutsideDoors' => '1']])->assertRedirect();

        $body = $this->api->callsTo('POST', '/api/v1/programs')[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame(['areaIds' => [], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []], $body['access']);
    }

    public function test_the_edit_form_draws_the_programs_access_and_sends_it_only_where_it_differs(): void
    {
        $this->managePrograms(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptPlaces();
        $access = ['areas' => [['id' => A::id('shop'), 'etag' => '"r98b56d02a6811f803d653bbe35704e75"', 'name' => 'Wood shop']], 'tools' => [['tool' => ['id' => A::id('laser'), 'etag' => '"rdd756efaa984ba3a8489174c25f83d28"', 'name' => 'Laser engraver'], 'instructorFirst' => true, 'unlockSeconds' => null]], 'startsBeforeSeconds' => 600, 'endsAfterSeconds' => 0, 'instructorFirstAtOutsideDoors' => false, 'unlockAreas' => []];
        $this->api->fallback('GET', '/api/v1/programs/'.self::PROGRAM, 200, self::program(['access' => $access]));
        $this->api->respond('PATCH', '/api/v1/programs/'.self::PROGRAM, 200, self::program());

        $html = (string) $this->get('/admin/programs/'.self::PROGRAM)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<input type="hidden" name="access\[areaIds\]\[\]" value="'.A::id('shop').'"\s*>.*?<span class="mh-chosen__type">Area</span>\s*<span class="mh-chosen__name" data-mh-pill-name>Wood shop</span>#s', $html, 'The area is a pill that says it is an area.');
        $this->assertMatchesRegularExpression('#<input type="hidden" name="access\[tools\]\['.A::id('laser').'\]\[on\]" value="1"\s*>.*?<span class="mh-chosen__type">Tool</span>\s*<span class="mh-chosen__name" data-mh-pill-name>Laser engraver</span>#s', $html, 'The tool is a pill that says it is a tool.');
        $this->assertStringContainsString('<label class="form-label required" for="program-access-startsBeforeMinutes">From, minutes before</label>', $html);
        $this->assertStringContainsString('<label class="form-label required" for="program-access-endsAfterMinutes">Until, minutes after</label>', $html);
        $this->assertStringContainsString('data-testid="eventAccessWindowHint">'.SessionAccessWords::WINDOW_HINT.'</p>', $html);
        $this->assertStringContainsString('name="access[startsBeforeMinutes]" value="10"', $html);
        $this->assertStringContainsString('name="access[endsAfterMinutes]" value="0"', $html);
        $this->assertSame(1, preg_match('#name="access\[drawn\]" value="([^"]*)"#', $html, $drawn), 'The form carries what it drew.');
        $asDrawn = ['sent' => '1', 'drawn' => html_entity_decode($drawn[1] ?? ''), 'areaIds' => [A::id('shop')], 'tools' => [A::id('laser') => ['on' => '1', 'instructorFirst' => '1']], 'startsBeforeMinutes' => '10', 'endsAfterMinutes' => '0'];

        $this->patch('/admin/programs/'.self::PROGRAM, ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'name' => 'Typed again', 'currency' => 'USD', 'drawn' => ['name' => 'Safety class one'], 'access' => $asDrawn])->assertRedirect();
        $this->patch('/admin/programs/'.self::PROGRAM, ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'currency' => 'USD', 'drawn' => [], 'access' => [...$asDrawn, 'areaIds' => [A::id('shop'), A::id('building')]]])->assertRedirect();

        $calls = $this->api->callsTo('PATCH', '/api/v1/programs/'.self::PROGRAM);
        $this->assertIsArray($calls[0]['body']);
        $this->assertArrayNotHasKey('access', $calls[0]['body'], 'Access left as drawn is not sent.');
        $this->assertIsArray($calls[1]['body']);
        $this->assertSame(['areaIds' => [A::id('shop'), A::id('building')], 'tools' => [['toolId' => A::id('laser'), 'instructorFirst' => true]], 'startsBeforeSeconds' => 600, 'endsAfterSeconds' => 0, 'instructorFirstAtOutsideDoors' => false, 'unlockAreas' => []], $calls[1]['body']['access'], 'A change sends it whole.');
    }

    public function test_a_tool_kept_switched_on_is_drawn_and_sent_as_seconds(): void
    {
        $this->managePrograms(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptPlaces();
        $access = ['areas' => [], 'tools' => [['tool' => ['id' => A::id('laser'), 'etag' => '"rdd756efaa984ba3a8489174c25f83d28"', 'name' => 'Laser engraver'], 'instructorFirst' => false, 'unlockSeconds' => 5400]], 'startsBeforeSeconds' => 600, 'endsAfterSeconds' => 0, 'instructorFirstAtOutsideDoors' => false, 'unlockAreas' => []];
        $this->api->fallback('GET', '/api/v1/programs/'.self::PROGRAM, 200, self::program(['access' => $access]));
        $this->api->respond('PATCH', '/api/v1/programs/'.self::PROGRAM, 200, self::program());

        $html = (string) $this->get('/admin/programs/'.self::PROGRAM)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#name="access\[tools\]\['.A::id('laser').'\]\[unlock\]\[on\]" value="1" checked#', $html);
        $this->assertStringContainsString('Keep switched on', $html);
        $this->assertStringContainsString('<input type="hidden" name="access[tools]['.A::id('laser').'][line]" value="1">', $html, 'The tool\'s own line says its ticks were drawn.');
        $this->assertSame(1, preg_match('#name="access\[drawn\]" value="([^"]*)"#', $html, $drawn));
        $this->patch('/admin/programs/'.self::PROGRAM, ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'currency' => 'USD', 'drawn' => [], 'access' => ['sent' => '1', 'drawn' => html_entity_decode($drawn[1] ?? ''), 'areaIds' => [], 'tools' => [A::id('laser') => ['on' => '1', 'line' => '1', 'unlock' => ['on' => '1', 'hours' => '2', 'minutes' => '0']]], 'startsBeforeMinutes' => '10', 'endsAfterMinutes' => '0']])->assertRedirect();

        $body = $this->api->callsTo('PATCH', '/api/v1/programs/'.self::PROGRAM)[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame([['toolId' => A::id('laser'), 'instructorFirst' => false, 'unlockSeconds' => 7200]], $body['access']['tools'] ?? null);
    }

    public function test_an_untouched_program_with_a_window_of_seconds_sends_no_access(): void
    {
        $this->managePrograms(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptPlaces();
        $access = ['areas' => [], 'tools' => [], 'startsBeforeSeconds' => 90, 'endsAfterSeconds' => 45, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []];
        $this->api->fallback('GET', '/api/v1/programs/'.self::PROGRAM, 200, self::program(['access' => $access]));
        $this->api->respond('PATCH', '/api/v1/programs/'.self::PROGRAM, 200, self::program());

        $html = (string) $this->get('/admin/programs/'.self::PROGRAM)->assertOk()->getContent();

        $this->assertSame(1, preg_match('#name="access\[drawn\]" value="([^"]*)"#', $html, $drawn));
        $this->assertStringContainsString('name="access[drawnSeconds][startsBeforeMinutes]" value="90"', $html);
        $this->patch('/admin/programs/'.self::PROGRAM, ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'name' => 'Typed again', 'currency' => 'USD', 'drawn' => ['name' => 'Safety class one'], 'access' => [
            'sent' => '1', 'drawn' => html_entity_decode($drawn[1] ?? ''), 'startsBeforeMinutes' => '1', 'endsAfterMinutes' => '0', 'instructorFirstAtOutsideDoors' => '1',
            'drawnSeconds' => ['startsBeforeMinutes' => '90', 'endsAfterMinutes' => '45'],
        ]])->assertRedirect();

        $body = $this->api->callsTo('PATCH', '/api/v1/programs/'.self::PROGRAM)[0]['body'];
        $this->assertIsArray($body);
        $this->assertArrayNotHasKey('access', $body, 'A window left as drawn is the seconds it was drawn from, so nothing of access changed.');
    }

    public function test_an_admin_who_may_not_see_areas_or_tools_has_both_lists_disabled_with_their_places_kept(): void
    {
        $this->managePrograms();
        $access = ['areas' => [['id' => A::id('shop'), 'etag' => '"r98b56d02a6811f803d653bbe35704e75"', 'name' => 'Wood shop']], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []];
        $this->api->fallback('GET', '/api/v1/programs/'.self::PROGRAM, 200, self::program(['access' => $access]));

        $html = (string) $this->get('/admin/programs/'.self::PROGRAM)->assertOk()->getContent();

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/areas'));
        $this->assertMatchesRegularExpression('#formnovalidate data-mh-pills-add aria-expanded="false" aria-controls="program-accessPlaces-panel" disabled aria-describedby="program-accessPlaces-addWhyOff" data-testid="eventAccessPlacesAdd">#', $html, 'The add control is drawn disabled.');
        $this->assertStringContainsString('<div class="form-hint" id="program-accessPlaces-addWhyOff">'.NoPermission::WORDS.'</div>', $html);
        $this->assertMatchesRegularExpression('#<input type="hidden" name="access\[areaIds\]\[\]" value="'.A::id('shop').'"\s*>#', $html, 'The place set is kept, and may be removed.');
    }

    public function test_a_door_not_kept_unlocked_starts_at_the_window_around_the_programs_length_or_at_the_limit(): void
    {
        $this->managePrograms(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptPlaces();
        $access = ['areas' => [['id' => A::id('shop'), 'etag' => '"r98b56d02a6811f803d653bbe35704e75"', 'name' => 'Wood shop']], 'tools' => [], 'startsBeforeSeconds' => 600, 'endsAfterSeconds' => 0, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []];
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, self::program(['access' => $access, 'lengthSeconds' => 5400]));
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, self::program(['access' => $access]));

        $edit = (string) $this->get('/admin/programs/'.self::PROGRAM)->assertOk()->getContent();

        $this->assertStringContainsString('data-mh-pill-of="accessPlaces:'.A::id('shop').'" data-testid="eventAccessArea"', $edit, 'The door\'s own line follows its pill.');
        $this->assertStringContainsString('name="access[unlock]['.A::id('shop').'][hours]" value="1"', $edit);
        $this->assertStringContainsString('name="access[unlock]['.A::id('shop').'][minutes]" value="40"', $edit, 'Ten minutes before and an hour and a half.');
        $this->assertStringContainsString('From 10 minutes before the start. Up to 8 hours. Anyone can walk in, unrecorded.', $edit);

        $unknown = (string) $this->get('/admin/programs/'.self::PROGRAM)->assertOk()->getContent();

        $this->assertStringContainsString('name="access[unlock]['.A::id('shop').'][hours]" value="8"', $unknown, 'With no length known a door starts at the limit.');
        $this->assertStringContainsString('name="access[unlock]['.A::id('shop').'][minutes]" value="0"', $unknown);
    }

    public function test_a_program_whose_unlock_is_left_as_drawn_sends_no_access_and_one_changed_sends_it_whole(): void
    {
        $this->managePrograms(PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptPlaces();
        $shop = ['id' => A::id('shop'), 'etag' => '"r98b56d02a6811f803d653bbe35704e75"', 'name' => 'Wood shop'];
        $access = ['areas' => [$shop], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => [['area' => $shop, 'unlockSeconds' => 7230]]];
        $this->api->fallback('GET', '/api/v1/programs/'.self::PROGRAM, 200, self::program(['access' => $access]));
        $this->api->respond('PATCH', '/api/v1/programs/'.self::PROGRAM, 200, self::program());
        $this->api->respond('PATCH', '/api/v1/programs/'.self::PROGRAM, 200, self::program());

        $html = (string) $this->get('/admin/programs/'.self::PROGRAM)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#name="access\[unlock\]\['.A::id('shop').'\]\[on\]" value="1" checked#', $html);
        $this->assertSame(1, preg_match('#name="access\[drawn\]" value="([^"]*)"#', $html, $drawn));
        $asDrawn = ['sent' => '1', 'drawn' => html_entity_decode($drawn[1] ?? ''), 'areaIds' => [A::id('shop')], 'startsBeforeMinutes' => '15', 'endsAfterMinutes' => '15', 'instructorFirstAtOutsideDoors' => '1',
            'unlock' => [A::id('shop') => ['on' => '1', 'hours' => '2', 'minutes' => '0', 'drawnSeconds' => '7230']]];
        $this->patch('/admin/programs/'.self::PROGRAM, ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'name' => 'Typed again', 'currency' => 'USD', 'drawn' => ['name' => 'Safety class one'], 'access' => $asDrawn])->assertRedirect();
        $this->patch('/admin/programs/'.self::PROGRAM, ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'currency' => 'USD', 'drawn' => [], 'access' => [...$asDrawn, 'unlock' => [A::id('shop') => ['on' => '1', 'hours' => '3', 'minutes' => '0', 'drawnSeconds' => '7230']]]])->assertRedirect();

        $calls = $this->api->callsTo('PATCH', '/api/v1/programs/'.self::PROGRAM);
        $this->assertIsArray($calls[0]['body']);
        $this->assertArrayNotHasKey('access', $calls[0]['body'], 'An unlock left as drawn, to the second, changes nothing of access.');
        $this->assertIsArray($calls[1]['body']);
        $this->assertSame([['areaId' => A::id('shop'), 'unlockSeconds' => 10800]], $calls[1]['body']['access']['unlockAreas']);
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/rosterTypes', 200, SessionsScreenTestCase::rosterTypes());
        $this->api->fallback('GET', '/api/v1/programs/'.self::PROGRAM.'/instructors', 200, A::list([]));
    }

    /**
     * Sign in an admin who reads and manages programs, with any more permissions.
     *
     * @param  PermissionKey  ...$more  The permissions beside.
     */
    private function managePrograms(PermissionKey ...$more): void
    {
        $this->signInHolding(array_map(static fn (PermissionKey $permission): string => $permission->value, [PermissionKey::EventsProgramView, PermissionKey::EventsProgramCreate, PermissionKey::EventsProgramDelete, PermissionKey::EventsProgramEdit, PermissionKey::EventsProgramInstructorCreate, PermissionKey::EventsProgramInstructorDelete, ...array_values($more)]));
    }

    /**
     * Script the areas and tools the fields offer: a building with a shop inside it, and a laser cutter.
     */
    private function scriptPlaces(): void
    {
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('shop', 'Wood shop', 'building'), PlaceScreensTest::area('building', 'Main building')]));
        $this->api->fallback('GET', '/api/v1/tools', 200, A::list([PlaceScreensTest::tool('laser', 'Laser engraver')]));
    }

    /**
     * The program as the API answers it, with nothing of access set but its start.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function program(array $fields = []): array
    {
        return ['etag' => '"r3af261c0f037f7fb8e0a16e7b56638c0"', ...[
            'id' => self::PROGRAM,
            'etag' => '"re035a1ac57e1511d9084226cca82b005"',
            'name' => 'Safety class one',
            'description' => '',
            'pricingLevels' => PricingLevelAnswers::one(null, null, null),
            'categories' => [],
            'whoCanCome' => ['audience' => 'members', 'ageLines' => [['fromAge' => 0, 'untilAge' => null, 'line' => 'alone']]],
            'rosterType' => 'standard',
            'rosterTypeDeclared' => true, 'itemIds' => [], 'keepsMaterialsFee' => false, 'rosterScope' => 'registered', 'instructorEditableFields' => [], 'documents' => [],
            'access' => ['areas' => [], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []],
            'descriptionText' => '', 'type' => 'class', 'agreementsAsked' => true, 'registration' => 'here', 'effectiveTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false], 'sessionReviewPictures' => [], 'grantedCertifications' => [],
            'refreshedCertifications' => [],
            'requiredCertifications' => [],

            'needsMoreInstructors' => false,
            'createdAt' => A::MOMENT,
            'updatedAt' => A::MOMENT,
        ], ...$fields];
    }
}
