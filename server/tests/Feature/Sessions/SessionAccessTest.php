<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\SessionPlaceType;
use App\Http\Requests\Areas\CreateAreaRequest;
use App\Http\Requests\Programs\ChangeProgramRequest;
use App\Http\Requests\Programs\CreateProgramRequest;
use App\Http\Requests\Tools\CreateToolRequest;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionAccessArea;
use App\Models\Sessions\SessionAccessTool;
use App\Services\Audit\MigrationWindow;
use App\Services\Certifications\Certifications;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Programs\ProgramCertifications;
use App\Services\Programs\ProgramInstructors;
use App\Services\Programs\Programs;
use App\Services\Sessions\SessionRepository;
use App\Support\Access\AccessSettings;
use App\Support\Audit\Actor;
use App\Support\Certifications\CertificationDetails;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Permissions\GrantLimit;
use App\Support\Programs\NewProgram;
use App\Support\Refusal;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\SessionInput;
use App\Support\Sessions\SessionPlaceInput;
use App\Support\Sessions\SessionTimesInput;
use Database\Fixtures\MembershipFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;

/**
 * What a registration for a session lets its holder into (docs/design.md EVT-34, D122, R392, R412): an
 * admin who runs sessions sets it whole on a session as `access` of the session's change, alone or beside its
 * other facts, naming only areas and tools they may see, and so does an integration key given the session's
 * permission; it is answered on the managed session, audited on a line of its own, and refuses a field it does
 * not declare, a bound passed, a session it does not know and a canceled session, a refusal of either the
 * access or the facts changing neither. A class takes its program's when it is made and keeps it when the
 * program changes, a session started from another and a repeat take that event's, and a session of a session starts
 * with no place, a quarter of an hour either side and an outside door that waits, unless it is made with
 * an access of its own. A door kept unlocked by
 * itself (EVT-39) is one of the areas, named once, no longer than the setting at the save, and travels
 * with the rest; a class an import brings published keeps none.
 */
final class SessionAccessTest extends SessionsTestCase
{
    /** The form requests of the other parts these tests call, forgotten after each call. */
    private const array OTHER_FORM_REQUESTS = [CreateAreaRequest::class, CreateToolRequest::class, CreateProgramRequest::class, ChangeProgramRequest::class];

    /** @var array<string, string> The headers of an admin who makes areas and tools. */
    private array $builder = [];

    /** @var array<string, string> The name of each area and tool made, by its id. */
    private array $names = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        [, $this->builder] = $this->signedIn([Permission::AccessAreaCreate, Permission::AccessAreaDelete, Permission::AccessAreaEdit, Permission::AccessToolCreate, Permission::AccessToolDelete, Permission::AccessToolEdit]);
    }

    /**
     * Call an operation, as the base class does, forgetting the other parts' form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach (self::OTHER_FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    public function test_an_events_access_is_set_whole_answered_as_declared_and_audited_and_a_setting_that_changes_nothing_writes_nothing(): void
    {
        [$admin, $as] = $this->seeingAdmin();
        $session = $this->eventSession();
        $front = $this->area('Front door');
        $shop = $this->area('Shop');
        $saw = $this->tool('Saw');
        $lathe = $this->tool('Lathe');
        $path = '/api/v1/sessions/'.$session->public_id;

        $response = $this->sendAccess($path, self::body([$shop, $front], [[$saw, false], [$lathe, true]], 600, 1800, false), $as)->assertStatus(200);

        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['id', 'etag', 'title', 'whoCanCome', 'startsAt', 'endsAt', 'startsOn', 'whole', 'type', 'program', 'description', 'descriptionText', 'categories', 'place', 'areas', 'registration', 'seats', 'pricingLevels', 'priceFor', 'severalPricingLevels', 'asks', 'agreementsAsked', 'agreements', 'dateOfBirthAsked', 'over', 'started', 'yours', 'guestLimit', 'requiredCertifications', 'grantedCertifications', 'waitlistMode', 'instructors', 'registeredCount', 'registeredGuestCount', 'checkedInCount', 'completedCount', 'noShowCount', 'guestsCheckedInCount', 'rosterType', 'documents', 'links', 'programLinks', 'inRun', 'state', 'private', 'onlineLink', 'recordedAt', 'createdAt', 'publishedAt', 'firstOfRunId', 'runEndsOn', 'recurrence', 'access', 'waitlistModeOwn', 'instructorsNotCertified', 'mayTakeAttendance', 'maySubmitAttendance', 'listings', 'ranges', 'pricingLevelChangeAllowed', 'registrationClosesHoursBefore', 'cancelHoursBefore', 'cancellationFeePercent', 'itemIds', 'keepsMaterialsFee', 'effectiveTerms'], array_keys((array) $response->json()));
        $response->assertJsonPath('access', [
            'areas' => [['id' => $front, 'name' => $this->names[$front]], ['id' => $shop, 'name' => $this->names[$shop]]],
            'tools' => [['tool' => ['id' => $lathe, 'name' => $this->names[$lathe]], 'instructorFirst' => true, 'unlockSeconds' => null], ['tool' => ['id' => $saw, 'name' => $this->names[$saw]], 'instructorFirst' => false, 'unlockSeconds' => null]],
            'startsBeforeSeconds' => 600,
            'endsAfterSeconds' => 1800,
            'instructorFirstAtOutsideDoors' => false,
            'unlockAreas' => [],
        ]);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->assertJsonPath('access', $response->json('access'));
        $entries = DB::table('audit_entries')->where('operation_id', 'changeSession')->where('actor_person_id', $admin->public_id)->get();
        $actions = array_count_values($entries->pluck('action')->all());
        ksort($actions);
        $this->assertSame(['created' => 4, 'updated' => 1], ApiTestCase::withoutTags($actions), 'Two areas and two tools added, and the event\'s window changed.');

        $before = $this->auditEntries();
        $this->sendAccess($path, self::body([$front, $shop], [[$lathe, true], [$saw, false]], 600, 1800, false), $as)->assertStatus(200);
        $this->assertSame($before, $this->auditEntries(), 'The same access in another order writes nothing.');

        $this->sendAccess($path, self::body([$front], [[$saw, true]], 0, 7200, true), $as)->assertStatus(200)
            ->assertJsonPath('access.areas', [['id' => $front, 'name' => $this->names[$front]]])
            ->assertJsonPath('access.tools', [['tool' => ['id' => $saw, 'name' => $this->names[$saw]], 'instructorFirst' => true, 'unlockSeconds' => null]])
            ->assertJsonPath('access.startsBeforeSeconds', 0)->assertJsonPath('access.endsAfterSeconds', 7200)->assertJsonPath('access.instructorFirstAtOutsideDoors', true);
        $this->assertSame(1, $this->stored(SessionAccessArea::class)->where('session_id', $session->id)->count());
        $this->assertSame([true], $this->stored(SessionAccessTool::class)->where('session_id', $session->id)->pluck('instructor_first')->all());

        $this->sendAccess($path, self::body([], [], 900, 900, true), $as)->assertStatus(200)->assertJsonPath('access.areas', [])->assertJsonPath('access.tools', []);
        $this->assertSame(0, $this->stored(SessionAccessArea::class)->where('session_id', $session->id)->count() + $this->stored(SessionAccessTool::class)->where('session_id', $session->id)->count());
    }

    public function test_an_event_is_made_with_the_access_it_is_sent(): void
    {
        [, $as] = $this->seeingAdmin();
        $shop = $this->area('Shop');
        $saw = $this->tool('Saw');
        $body = [...$this->timesBody(), 'access' => self::body([$shop], [[$saw, false]], 600, 1800, false)];

        $response = $this->callOperationFromRead('POST', $this->sessionsOf('Open evening '.$this->unknownId()->value, [$this->ground->category()->id]), $body, [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201);

        $response->assertJsonPath('access', [
            'areas' => [['id' => $shop, 'name' => $this->names[$shop]]],
            'tools' => [['tool' => ['id' => $saw, 'name' => $this->names[$saw]], 'instructorFirst' => false, 'unlockSeconds' => null]],
            'startsBeforeSeconds' => 600,
            'endsAfterSeconds' => 1800,
            'instructorFirstAtOutsideDoors' => false,
            'unlockAreas' => [],
        ]);
    }

    public function test_a_place_the_caller_may_not_see_is_refused_as_one_that_does_not_exist(): void
    {
        $session = $this->eventSession();
        $seen = $this->area('Seen');
        $unseen = $this->area('Unseen');
        $unseenTool = $this->tool('Unseen tool', $unseen);
        $retired = $this->area('Retired');
        $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$retired, null, $this->builder)->assertSuccessful();
        [$admin, $as] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $this->seeOnly($admin, $seen);
        $path = '/api/v1/sessions/'.$session->public_id;

        $this->sendAccess($path, self::body([$seen], [], 900, 900, true), $as)->assertStatus(200)->assertJsonPath('access.areas.0.id', $seen);
        $refusals = [];
        foreach ([$unseen, $retired, $this->unknownId()->value] as $areaId) {
            $refusals[] = $this->sendAccess($path, self::body([$seen, $areaId], [], 900, 900, true), $as)->assertStatus(422)->json('error');
        }
        $this->assertSame('unknownReference', $refusals[0]['code']);
        $this->assertSame([$refusals[0], $refusals[0]], [$refusals[1], $refusals[2]], 'An area not seen, a retired one and none answer alike.');
        $this->assertSame(['access.areaIds.1'], array_keys((array) $refusals[0]['fields']));
        $this->sendAccess($path, self::body([], [[$unseenTool, true]], 900, 900, true), $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['access.tools.0.toolId']]]);
        [, $blind] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $this->sendAccess($path, self::body([$seen, $unseen], [], 900, 900, true), $blind)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->sendAccess($path, self::body([$seen], [], 900, 900, true), $blind)->assertStatus(200);

        $this->assertSame([$this->areaKey($seen)], $this->stored(SessionAccessArea::class)->where('session_id', $session->id)->pluck('area_id')->all());
    }

    public function test_a_place_on_the_event_that_the_caller_may_not_see_is_kept_exactly_as_it_stands_and_any_change_of_it_is_refused(): void
    {
        $session = $this->eventSession();
        $seen = $this->area('Seen');
        $unseen = $this->area('Unseen');
        $quiet = $this->area('Quiet unseen');
        $other = $this->area('Other unseen');
        $unseenTool = $this->tool('Unseen tool', $unseen);
        [, $all] = $this->seeingAdmin();
        [$admin, $as] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $this->seeOnly($admin, $seen);
        $path = '/api/v1/sessions/'.$session->public_id;
        $this->sendAccess($path, self::body([$seen, $unseen, $quiet], [[$unseenTool, true]], 300, 600, true, [$unseen => 600]), $all)->assertStatus(200);
        $shown = $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->json('access');
        $this->assertEqualsCanonicalizing([$quiet, $seen, $unseen], array_column($shown['areas'], 'id'), 'The caller is shown every place of the arrangement.');
        $stored = fn (): array => [
            $this->stored(SessionAccessArea::class)->where('session_id', $session->id)->orderBy('area_id')->pluck('area_id')->all(),
            $this->unlocksOf($session),
            array_map(static fn (mixed $first): bool => (bool) $first, $this->stored(SessionAccessTool::class)->where('session_id', $session->id)->pluck('instructor_first', 'tool_id')->all()),
        ];
        $areaKeys = array_map($this->areaKey(...), [$seen, $unseen, $quiet]);
        sort($areaKeys);
        $asItStands = [$areaKeys, [$this->areaKey($unseen) => 600], [$this->toolKey($unseenTool) => true]];

        $this->sendAccess($path, self::body([$seen, $unseen, $quiet], [[$unseenTool, true]], 300, 600, true, [$unseen => 600]), $as)->assertStatus(200)->assertJsonPath('access.startsBeforeSeconds', 300);
        $this->assertSame($asItStands, $stored(), 'Sent as it stands, it is kept and nothing of it changes.');
        $changes = [
            'a tool no longer waiting for an instructor' => [self::body([$seen, $unseen, $quiet], [[$unseenTool, false]], 300, 600, true, [$unseen => 600]), 'access.tools.0.toolId'],
            'a door kept unlocked longer' => [self::body([$seen, $unseen, $quiet], [[$unseenTool, true]], 300, 600, true, [$unseen => 1200]), 'access.areaIds.1'],
            'a door no longer kept unlocked' => [self::body([$seen, $unseen, $quiet], [[$unseenTool, true]], 300, 600, true), 'access.areaIds.1'],
            'a door newly kept unlocked' => [self::body([$seen, $unseen, $quiet], [[$unseenTool, true]], 300, 600, true, [$unseen => 600, $quiet => 600]), 'access.areaIds.2'],
            'a place newly named' => [self::body([$seen, $unseen, $quiet, $other], [[$unseenTool, true]], 300, 600, true, [$unseen => 600]), 'access.areaIds.3'],
        ];
        foreach ($changes as $what => [$body, $field]) {
            $this->sendAccess($path, $body, $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => [$field]]]);
            $this->assertSame($asItStands, $stored(), $what.' is refused and changes nothing.');
        }
        $this->sendAccess($path, self::body([$seen], [], 300, 600, true), $as)->assertStatus(200);
        $this->assertSame($asItStands, $stored(), 'Left out, a place the caller may not see is kept as it stands.');

        $this->sendAccess($path, self::body([$seen], [], 300, 600, true), $all)->assertStatus(200)->assertJsonPath('access.tools', []);
        $this->assertSame([[$this->areaKey($seen)], [], []], $stored(), 'A caller who sees a place drops it by leaving it out.');
        $this->sendAccess($path, self::body([$seen, $other], [[$unseenTool, true]], 300, 600, false), $all)->assertStatus(200);
        $this->assertSame([$this->toolKey($unseenTool) => true], $stored()[2], 'A caller who sees every place adds any.');
    }

    public function test_a_save_of_a_range_keeps_each_events_own_unseen_places_and_spreads_none(): void
    {
        $first = $this->eventSession();
        [, $all] = $this->seeingAdmin();
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$first->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 3]], [...$all, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201);
        $run = [$this->fresh($first), ...$this->stored(Session::class)->where('first_of_run_session_id', $first->id)->orderBy('id')->get()->all()];
        $this->assertCount(3, $run);
        $seen = $this->area('Seen');
        $unseen = $this->area('Unseen');
        $own = $this->area('Own unseen');
        [$admin, $as] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $this->seeOnly($admin, $seen);
        $this->sendAccess('/api/v1/sessions/'.$run[0]->public_id, self::body([$unseen], [], 900, 900, true, [$unseen => 600]), $all)->assertStatus(200);
        $this->sendAccess('/api/v1/sessions/'.$run[1]->public_id, self::body([], [], 900, 900, true), $all)->assertStatus(200);
        $this->sendAccess('/api/v1/sessions/'.$run[2]->public_id, self::body([$own], [], 900, 900, true), $all)->assertStatus(200);
        $areasOf = fn (Session $one): array => $this->stored(SessionAccessArea::class)->where('session_id', $one->id)->orderBy('area_id')->pluck('area_id')->all();

        $windows = fn (): array => array_map(fn (Session $one): int => $this->fresh($one)->access_starts_before_seconds, $run);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$run[1]->public_id, ['access' => self::body([$seen], [], 300, 900, true), 'range' => 'allSessions'], $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['access.startsBeforeSeconds']]]);
        $this->assertSame([900, 900, 900], $windows(), 'Saved through an event that holds none, a window an event of the range would change while it holds a place the caller may not see refuses the whole save.');
        $this->assertSame([], $areasOf($run[1]));

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$run[0]->public_id, ['access' => self::body([$seen, $unseen], [], 900, 900, true, [$unseen => 600]), 'range' => 'allSessions'], $as)->assertStatus(200);

        $this->assertSame([$this->areaKey($seen), $this->areaKey($unseen)], $areasOf($run[0]));
        $this->assertSame([$this->areaKey($unseen) => 600], $this->unlocksOf($run[0]));
        $this->assertSame([$this->areaKey($seen)], $areasOf($run[1]), 'A place the caller may not see reaches no event it was not on.');
        $this->assertSame([], $this->unlocksOf($run[1]));
        $this->assertSame([$this->areaKey($seen), $this->areaKey($own)], $areasOf($run[2]), 'Each event keeps its own.');
        $this->assertSame([900, 900, 900], $windows(), 'Each event keeps its window as it stands.');
    }

    public function test_a_place_on_a_programs_usual_arrangement_that_the_caller_may_not_see_is_kept_as_it_stands_and_a_change_of_it_or_a_new_one_is_refused(): void
    {
        $seen = $this->area('Seen');
        $unseen = $this->area('Unseen');
        $other = $this->area('Other unseen');
        $unseenTool = $this->tool('Unseen tool', $unseen);
        [, $all] = $this->seeingAdmin();
        [$admin, $as] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $this->seeOnly($admin, $seen);
        $program = $this->callOperationFromRead('POST', '/api/v1/programs', [
            'type' => 'class',
            'name' => 'Program '.$this->unknownId()->value,
            'lengthSeconds' => 3600,
            'access' => self::body([$seen, $unseen], [[$unseenTool, true]], 0, 0, false),
        ], [...$all, 'Idempotency-Key' => 'program-'.$this->unknownId()->value])->assertStatus(201);
        $path = '/api/v1/programs/'.$program->json('id');

        $this->callOperationFromRead('PATCH', $path, ['access' => self::body([$unseen, $seen], [[$unseenTool, true]], 0, 0, false)], $as)->assertStatus(200)
            ->assertJsonPath('access.startsBeforeSeconds', 0)->assertJsonCount(2, 'access.areas');
        $this->callOperationFromRead('PATCH', $path, ['access' => self::body([$unseen, $seen], [[$unseenTool, false]], 0, 0, false)], $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['access.tools.0.toolId']]]);
        $this->callOperationFromRead('PATCH', $path, ['access' => self::body([$seen], [], 0, 0, false)], $as)->assertStatus(200)
            ->assertJsonCount(2, 'access.areas')->assertJsonPath('access.tools.0.instructorFirst', true);
        $this->callOperationFromRead('PATCH', $path, ['access' => self::body([$seen, $unseen, $other], [], 0, 0, false)], $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['access.areaIds.2']]]);
        $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonCount(2, 'access.areas');
    }

    public function test_a_member_in_good_standing_who_sees_tools_in_one_area_names_no_tool_elsewhere_on_a_class_or_a_program(): void
    {
        $session = $this->eventSession();
        $seen = $this->area('Seen');
        $unseen = $this->area('Unseen');
        $seenTool = $this->tool('Seen tool', $seen);
        $unseenTool = $this->tool('Unseen tool', $unseen);
        $loose = $this->tool('Tool in no area');
        [$admin, $as] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $this->seeOnly($admin, $seen);
        $this->app->make(MembershipFixture::class)->inGoodStanding(null, $admin);
        $path = '/api/v1/sessions/'.$session->public_id;

        $this->sendAccess($path, self::body([], [[$seenTool, false]], 900, 900, true), $as)->assertStatus(200)->assertJsonPath('access.tools.0.tool.id', $seenTool);
        foreach ([$unseenTool, $loose] as $toolId) {
            $this->sendAccess($path, self::body([], [[$toolId, false]], 900, 900, true), $as)->assertStatus(422)
                ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['access.tools.0.toolId']]]);
            $this->callOperationFromRead('POST', '/api/v1/programs', [
                'type' => 'class',
                'name' => 'Program '.$this->unknownId()->value,
                'lengthSeconds' => 3600,
                'access' => self::body([], [[$toolId, false]], 900, 900, true),
            ], [...$as, 'Idempotency-Key' => 'program-'.$this->unknownId()->value])->assertStatus(422)
                ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['access.tools.0.toolId']]]);
        }
        $this->assertSame([$this->toolKey($seenTool)], $this->stored(SessionAccessTool::class)->where('session_id', $session->id)->pluck('tool_id')->all(), 'Seeing every tool by standing names none on a class.');
    }

    public function test_an_input_it_does_not_take_is_refused_and_changes_nothing(): void
    {
        [, $as] = $this->seeingAdmin();
        $session = $this->eventSession();
        $area = $this->area('Door');
        $tool = $this->tool('Drill');
        $path = '/api/v1/sessions/'.$session->public_id;
        $whole = self::body([$area], [[$tool, true]], 900, 900, true);
        $tooMany = [];
        for ($index = 0; $index < 26; $index++) {
            $tooMany[] = $this->unknownId()->value;
        }

        foreach ([
            'note' => [...$whole, 'note' => 'More.'],
            'startsBeforeSeconds' => [...$whole, 'startsBeforeSeconds' => 7201],
            'endsAfterSeconds' => [...$whole, 'endsAfterSeconds' => -1],
            'instructorFirstAtOutsideDoors' => [...$whole, 'instructorFirstAtOutsideDoors' => 'yes'],
            'areaIds' => [...$whole, 'areaIds' => $tooMany],
            'areaIds.1' => [...$whole, 'areaIds' => [$area, $area]],
            'tools' => [...$whole, 'tools' => [['toolId' => $tool, 'instructorFirst' => true], ['toolId' => $tool, 'instructorFirst' => false]]],
            'tools.0.instructorFirst' => [...$whole, 'tools' => [['toolId' => $tool]]],
            'tools.0.color' => [...$whole, 'tools' => [['toolId' => $tool, 'instructorFirst' => true, 'color' => 'red']]],
        ] as $field => $body) {
            $this->sendAccess($path, $body, $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['access.'.$field]]]);
        }
        $left = $whole;
        unset($left['tools']);
        $this->sendAccess($path, $left, $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['access.tools']]]);

        $this->assertSame(0, $this->stored(SessionAccessArea::class)->where('session_id', $session->id)->count());
        $this->assertSame(900, $this->fresh($session)->access_starts_before_seconds);
    }

    public function test_an_unknown_event_is_not_found_a_canceled_one_is_refused_and_a_caller_without_the_permission_or_the_scope_is_refused(): void
    {
        [, $as] = $this->seeingAdmin();
        [, $viewer] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::AccessAreaView]);
        $session = $this->eventSession();
        $area = $this->area('Door');
        $body = self::body([$area], [], 900, 900, true);

        $this->sendAccess('/api/v1/sessions/'.$this->unknownId()->value, $body, $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->sendAccess('/api/v1/sessions/'.$session->public_id, $body, $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->sendAccess('/api/v1/sessions/'.$session->public_id, $body)->assertStatus(401);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/cancel', ['reason' => 'No teacher.'], $as)->assertStatus(200);
        $this->sendAccess('/api/v1/sessions/'.$session->public_id, $body, $as)->assertStatus(409)->assertJsonPath('error.code', 'sessionCanceled');

        $this->assertSame(0, $this->stored(SessionAccessArea::class)->where('session_id', $session->id)->count());
    }

    public function test_the_facts_and_the_access_sent_together_are_each_a_line_of_the_audit_trail(): void
    {
        [$admin, $as] = $this->seeingAdmin();
        $session = $this->eventSession();
        $door = $this->area('Door');
        $before = $this->auditEntries();

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, ['note' => 'Bring gloves.', 'access' => self::body([$door], [], 600, 900, true)], $as)->assertStatus(200)
            ->assertJsonPath('access.areas.0.id', $door)->assertJsonPath('access.startsBeforeSeconds', 600);

        $this->assertGreaterThan($before, $this->auditEntries());
        $lines = DB::table('audit_entries')->where('operation_id', 'changeSession')->where('actor_person_id', $admin->public_id)->where('record_public_id', $session->public_id)->where('action', 'updated')->count();
        $this->assertSame(2, $lines, 'The facts and the window are written apart, each its own line.');
        $this->assertSame('Bring gloves.', $this->fresh($session)->note);
        $this->assertSame(1, DB::table('audit_entries')->where('operation_id', 'changeSession')->where('actor_person_id', $admin->public_id)->where('action', 'created')->count(), 'The area opened is a line of its own.');
    }

    public function test_a_refusal_of_the_access_or_of_the_facts_changes_neither(): void
    {
        [, $as] = $this->seeingAdmin();
        $session = $this->eventSession();
        $door = $this->area('Door');
        $path = '/api/v1/sessions/'.$session->public_id;
        $before = $this->auditEntries();

        $this->callOperationFromRead('PATCH', $path, ['note' => 'Bring gloves.', 'access' => self::body([$door, $this->unknownId()->value], [], 600, 900, true)], $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['access.areaIds.1']]]);
        $this->callOperationFromRead('PATCH', $path, ['programId' => $this->unknownId()->value, 'access' => self::body([$door], [], 600, 900, true)], $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference');

        $this->assertSame($before, $this->auditEntries());
        $this->assertNull($this->fresh($session)->note);
        $this->assertSame(900, $this->fresh($session)->access_starts_before_seconds);
        $this->assertSame(0, $this->stored(SessionAccessArea::class)->where('session_id', $session->id)->count());
    }

    public function test_an_integration_key_given_the_events_permission_sends_the_access_alone_and_its_line_names_the_key(): void
    {
        $session = $this->eventSession();
        $door = $this->area('Door');
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Key '.$this->unknownId()->value, [...self::everyPermissionOf([Area::Events]), Permission::AccessAreaView], null, null, $this->unknownId()));
        $key = ['MH-Integration-Key' => $made->text->text()];

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, ['access' => self::body([$door], [], 600, 900, true)], $key)->assertStatus(200)
            ->assertJsonPath('access.areas.0.id', $door);

        $this->assertSame([$this->areaKey($door)], $this->stored(SessionAccessArea::class)->where('session_id', $session->id)->pluck('area_id')->all());
        $this->assertSame(1, DB::table('audit_entries')->where('operation_id', 'changeSession')->where('actor_integration_key_id', $made->key->public_id)->where('action', 'created')->count());
    }

    public function test_a_class_whose_stored_facts_its_program_now_refuses_takes_the_access_alone_for_one_event_and_a_range_and_refuses_a_guest_limit_beside_it(): void
    {
        [, $as] = $this->seeingAdmin();
        $program = $this->app->make(Programs::class)->create(new NewProgram('Guest program '.$this->unknownId()->value, 'Text.', [new PricingLevelInput(null, null, null, $this->money(0), $this->money(0), null, null)], 7200, 10, [], ProgramType::ClassProgram, ProgramAudience::Everyone, [$this->ground->category()->id]));
        $this->assertInstanceOf(Program::class, $program);
        $start = $this->at(10);
        $class = $this->app->make(SessionRepository::class)->create($this->app->make(Programs::class)->find($program->public_id) ?? throw new \LogicException('The program is not found.'), new SessionInput([]), null, self::elsewhere(), new SessionTimesInput($start, $start->modify('+2 hours')));
        $this->assertInstanceOf(Session::class, $class);
        // A guest limit stored before every class asked agreements, which nothing takes now (R569).
        $this->app->make(MigrationWindow::class)->during(static fn (): int => DB::table('sessions')->where('id', $class->id)->update(['guest_limit' => 2]));
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$class->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 3]], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201);
        $run = [$this->fresh($class), ...$this->stored(Session::class)->where('first_of_run_session_id', $class->id)->orderBy('id')->get()->all()];
        $this->assertSame([2, 2, 2], array_map(fn (Session $one): int => (int) $this->fresh($one)->guest_limit, $run));
        $required = $this->app->make(Certifications::class)->create(new CertificationDetails('Laser safety '.$this->unknownId()->value, '', null, null, 60, 90, [], null, null));
        $this->app->make(ProgramCertifications::class)->setRequired($program, [$required]);
        $path = '/api/v1/sessions/'.$run[0]->public_id;
        $windows = fn (): array => array_map(fn (Session $one): int => $this->fresh($one)->access_starts_before_seconds, $run);

        $this->callOperationFromRead('PATCH', $path, ['guestLimit' => 2, 'access' => self::body([], [], 600, 900, true)], $as)->assertStatus(422)->assertJsonPath('error.code', 'guestsNotAllowed');
        $this->assertSame([900, 900, 900], $windows(), 'A guest limit sent beside it is judged, and its refusal changes neither.');

        $this->callOperationFromRead('PATCH', $path, ['access' => self::body([], [], 600, 900, true)], $as)->assertStatus(200)->assertJsonPath('access.startsBeforeSeconds', 600);
        $this->assertSame([600, 900, 900], $windows());
        $this->callOperationFromRead('PATCH', $path, ['access' => self::body([], [], 300, 900, true), 'range' => 'allSessions'], $as)->assertStatus(200);
        $this->assertSame([300, 300, 300], $windows(), 'The access alone reaches every class of the range.');
    }

    public function test_a_class_takes_its_programs_access_when_it_is_made_and_keeps_it_when_the_program_changes(): void
    {
        [, $as] = $this->seeingAdmin();
        $door = $this->area('Classroom door');
        $other = $this->area('Other door');
        $laser = $this->tool('Laser');
        $program = $this->callOperationFromRead('POST', '/api/v1/programs', [
            'type' => 'class',
            'name' => 'Laser class '.$this->unknownId()->value,
            'lengthSeconds' => 3600,
            'access' => self::body([$door], [[$laser, false]], 1200, 300, false, [$door => 5400]),
        ], [...$as, 'Idempotency-Key' => 'program-'.$this->unknownId()->value])->assertStatus(201);
        $access = $program->json('access');
        $this->assertSame([['area' => ['id' => $door, 'name' => $this->names[$door]], 'unlockSeconds' => 5400]], ApiTestCase::withoutTags($access['unlockAreas']));
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->json('id'), ['access' => self::body([$door, $this->unknownId()->value], [], 0, 0, true)], $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['access.areaIds.1']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->json('id'), ['access' => ['areaIds' => [$door]]], $as)->assertStatus(400)
            ->assertJsonStructure(['error' => ['fields' => ['access.tools', 'access.startsBeforeSeconds']]]);
        $this->callOperation('GET', '/api/v1/programs/'.$program->json('id'), headers: $as)->assertStatus(200)->assertJsonPath('access', $access);

        $session = $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->json('id').'/sessions', ['startsAt' => self::iso($this->at(4))], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201);
        $session->assertJsonPath('access', $access)->assertJsonPath('access.areas.0.id', $door)->assertJsonPath('access.tools.0.instructorFirst', false)->assertJsonPath('access.startsBeforeSeconds', 1200)
            ->assertJsonPath('access.unlockAreas.0.unlockSeconds', 5400);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->json('id'), ['access' => self::body([$door], [[$laser, false]], 1200, 300, false, [$door => 3600])], $as)->assertStatus(200)
            ->assertJsonPath('access.unlockAreas.0.unlockSeconds', 3600);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->json('id'), headers: $as)->assertStatus(200)->assertJsonPath('access', $access);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->json('id'), ['access' => self::body([$other], [], 0, 0, true)], $as)->assertStatus(200)
            ->assertJsonPath('access.areas.0.id', $other)->assertJsonPath('access.tools', [])->assertJsonPath('access.unlockAreas', []);

        $this->callOperation('GET', '/api/v1/sessions/'.$session->json('id'), headers: $as)->assertStatus(200)->assertJsonPath('access', $access);
        $later = $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->json('id').'/sessions', [...$this->timesBody()], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201);
        $later->assertJsonPath('access.areas.0.id', $other)->assertJsonPath('access.startsBeforeSeconds', 0)->assertJsonPath('access.unlockAreas', []);
    }

    public function test_an_event_started_from_another_and_a_repeat_take_that_events_access_and_a_new_session_starts_with_its_programs(): void
    {
        [, $as] = $this->seeingAdmin();
        $session = $this->eventSession();
        $area = $this->area('Hall');
        $tool = $this->tool('Press');
        $set = $this->sendAccess('/api/v1/sessions/'.$session->public_id, self::body([$area], [[$tool, true]], 300, 600, false, [$area => 7200]), $as)->assertStatus(200)->json('access');
        $this->assertSame([['area' => ['id' => $area, 'name' => $this->names[$area]], 'unlockSeconds' => 7200]], ApiTestCase::withoutTags($set['unlockAreas']));

        $this->callOperationFromRead('POST', '/api/v1/programs/'.$this->programIdOf($session).'/sessions', ['fromSessionId' => $session->public_id, ...$this->timesBody(9)], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201)->assertJsonPath('access', $set);
        $repeats = $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 3]], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201);
        $this->assertSame([$set, $set], array_column((array) $repeats->json('items'), 'access'));
        $category = $this->ground->category();

        $this->callOperationFromRead('POST', $this->sessionsOf('Fresh', [$category->id]), [...$this->timesBody()], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201)
            ->assertJsonPath('access', ['areas' => [], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []]);
    }

    public function test_an_events_door_kept_unlocked_is_set_changed_and_switched_off_answered_and_audited_and_a_save_that_changes_nothing_writes_nothing(): void
    {
        [$admin, $as] = $this->seeingAdmin();
        $session = $this->eventSession();
        $front = $this->area('Front door');
        $shop = $this->area('Shop');
        $path = '/api/v1/sessions/'.$session->public_id;
        $entries = static fn (): int => DB::table('audit_entries')->where('operation_id', 'changeSession')->where('actor_person_id', $admin->public_id)->count();

        $this->sendAccess($path, self::body([$front, $shop], [], 900, 900, true, [$shop => 3600]), $as)->assertStatus(200)
            ->assertJsonPath('access.unlockAreas', [['area' => ['id' => $shop, 'name' => $this->names[$shop]], 'unlockSeconds' => 3600]]);
        $this->assertSame([$this->areaKey($shop) => 3600], $this->unlocksOf($session));

        $before = $entries();
        $answer = $this->sendAccess($path, self::body([$front, $shop], [], 900, 900, true, [$shop => 7200]), $as)->assertStatus(200)
            ->assertJsonPath('access.unlockAreas.0.unlockSeconds', 7200);
        $this->assertSame($before + 1, $entries(), 'A change of the time alone is written on the area\'s row.');
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->assertJsonPath('access', $answer->json('access'));

        $this->sendAccess($path, self::body([$shop, $front], [], 900, 900, true, [$shop => 7200]), $as)->assertStatus(200);
        $this->assertSame($before + 1, $entries(), 'The same time again writes nothing.');

        $this->sendAccess($path, self::body([$front, $shop], [], 900, 900, true), $as)->assertStatus(200)->assertJsonPath('access.unlockAreas', []);
        $this->assertSame([], $this->unlocksOf($session), 'Left out, the door is locked from then.');
        $this->assertSame($before + 2, $entries());
    }

    public function test_a_programs_door_kept_unlocked_is_set_and_changed_and_a_change_that_changes_nothing_writes_nothing(): void
    {
        [$admin, $as] = $this->seeingAdmin();
        $door = $this->area('Classroom door');
        $entries = static fn (): int => DB::table('audit_entries')->where('operation_id', 'changeProgram')->where('actor_person_id', $admin->public_id)->count();
        $program = $this->callOperationFromRead('POST', '/api/v1/programs', [
            'type' => 'class',
            'name' => 'Wood class '.$this->unknownId()->value,
            'lengthSeconds' => 3600,
            'access' => self::body([$door], [], 900, 900, true, [$door => 1800]),
        ], [...$as, 'Idempotency-Key' => 'program-'.$this->unknownId()->value])->assertStatus(201)
            ->assertJsonPath('access.unlockAreas', [['area' => ['id' => $door, 'name' => $this->names[$door]], 'unlockSeconds' => 1800]]);
        $path = '/api/v1/programs/'.$program->json('id');

        $this->callOperationFromRead('PATCH', $path, ['access' => self::body([$door], [], 900, 900, true, [$door => 2700])], $as)->assertStatus(200)->assertJsonPath('access.unlockAreas.0.unlockSeconds', 2700);
        $this->assertSame(1, $entries(), 'A change of the time alone is written on the area\'s row.');
        $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonPath('access.unlockAreas.0.unlockSeconds', 2700);

        $this->callOperationFromRead('PATCH', $path, ['access' => self::body([$door], [], 900, 900, true, [$door => 2700])], $as)->assertStatus(200);
        $this->assertSame(1, $entries(), 'The same time again writes nothing.');

        $this->callOperationFromRead('PATCH', $path, ['access' => self::body([$door], [], 900, 900, true)], $as)->assertStatus(200)->assertJsonPath('access.unlockAreas', []);
        $this->assertSame(2, $entries());
    }

    public function test_a_door_kept_unlocked_that_is_not_among_the_areas_or_is_named_twice_is_refused(): void
    {
        [, $as] = $this->seeingAdmin();
        $session = $this->eventSession();
        $door = $this->area('Door');
        $hall = $this->area('Hall');
        $path = '/api/v1/sessions/'.$session->public_id;
        $whole = self::body([$door], [], 900, 900, true);

        $this->sendAccess($path, [...$whole, 'unlockAreas' => [['areaId' => $hall, 'unlockSeconds' => 600]]], $as)->assertStatus(400)
            ->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields', ['access.unlockAreas.0.areaId' => 'A door kept unlocked is one of the doors it opens.']);
        $this->sendAccess($path, [...$whole, 'unlockAreas' => [['areaId' => $door, 'unlockSeconds' => 600], ['areaId' => $door, 'unlockSeconds' => 900]]], $as)->assertStatus(400)
            ->assertJsonPath('error.fields', ['access.unlockAreas.1.areaId' => 'Each door is named once.']);
        $this->sendAccess($path, [...$whole, 'unlockAreas' => [['areaId' => $door, 'unlockSeconds' => 59]]], $as)->assertStatus(400)
            ->assertJsonStructure(['error' => ['fields' => ['access.unlockAreas.0.unlockSeconds']]]);
        $this->assertSame([], $this->unlocksOf($session));

        $program = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Door class '.$this->unknownId()->value, 'lengthSeconds' => 3600], [...$as, 'Idempotency-Key' => 'program-'.$this->unknownId()->value])->assertStatus(201);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->json('id'), ['access' => [...$whole, 'unlockAreas' => [['areaId' => $hall, 'unlockSeconds' => 600]]]], $as)->assertStatus(400)
            ->assertJsonPath('error.fields', ['access.unlockAreas.0.areaId' => 'A door kept unlocked is one of the doors it opens.']);
    }

    public function test_a_time_above_the_setting_is_refused_naming_its_field_on_every_operation_that_takes_it(): void
    {
        [, $as] = $this->seeingAdmin();
        $session = $this->eventSession();
        $door = $this->area('Door');
        $words = 'A door is kept unlocked for at most 8 hours.';
        $tooLong = self::body([$door], [], 900, 900, true, [$door => AccessSettings::DEFAULT_DOOR_UNLOCK_MAX_SECONDS + 1]);

        $this->sendAccess('/api/v1/sessions/'.$session->public_id, $tooLong, $as)->assertStatus(400)
            ->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.message', $words)->assertJsonPath('error.fields', ['access.unlockAreas.0.unlockSeconds' => $words]);
        $this->assertSame([], $this->unlocksOf($session));
        $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Long class '.$this->unknownId()->value, 'lengthSeconds' => 3600, 'access' => $tooLong], [...$as, 'Idempotency-Key' => 'program-'.$this->unknownId()->value])->assertStatus(400)
            ->assertJsonPath('error.fields', ['access.unlockAreas.0.unlockSeconds' => $words]);
        $program = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Long class '.$this->unknownId()->value, 'lengthSeconds' => 3600], [...$as, 'Idempotency-Key' => 'program-'.$this->unknownId()->value])->assertStatus(201);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->json('id'), ['access' => $tooLong], $as)->assertStatus(400)
            ->assertJsonPath('error.fields', ['access.unlockAreas.0.unlockSeconds' => $words]);

        $this->sendAccess('/api/v1/sessions/'.$session->public_id, self::body([$door], [], 900, 900, true, [$door => AccessSettings::DEFAULT_DOOR_UNLOCK_MAX_SECONDS]), $as)->assertStatus(200)
            ->assertJsonPath('access.unlockAreas.0.unlockSeconds', AccessSettings::DEFAULT_DOOR_UNLOCK_MAX_SECONDS);
    }

    public function test_a_lowered_limit_rewrites_no_time_stored_and_refuses_its_next_save(): void
    {
        [, $as] = $this->seeingAdmin();
        $session = $this->eventSession();
        $door = $this->area('Door');
        $path = '/api/v1/sessions/'.$session->public_id;
        $body = self::body([$door], [], 900, 900, true, [$door => AccessSettings::DEFAULT_DOOR_UNLOCK_MAX_SECONDS]);
        $this->sendAccess($path, $body, $as)->assertStatus(200);

        // The settings this test reads are its own, held in memory, so lowering one leaves nothing behind.
        $this->settings->set(AccessSettings::DOOR_UNLOCK_MAX_SECONDS, 27000);

        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->assertJsonPath('access.unlockAreas.0.unlockSeconds', AccessSettings::DEFAULT_DOOR_UNLOCK_MAX_SECONDS);
        $this->sendAccess($path, $body, $as)->assertStatus(400)
            ->assertJsonPath('error.fields', ['access.unlockAreas.0.unlockSeconds' => 'A door is kept unlocked for at most 7 hours 30 minutes.']);
        $this->assertSame([$this->areaKey($door) => AccessSettings::DEFAULT_DOOR_UNLOCK_MAX_SECONDS], $this->unlocksOf($session));
        $this->settings->set(AccessSettings::DOOR_UNLOCK_MAX_SECONDS, 2700);
        $this->sendAccess($path, $body, $as)->assertStatus(400)->assertJsonPath('error.message', 'A door is kept unlocked for at most 45 minutes.');
    }

    public function test_the_window_and_the_outside_doors_are_kept_while_the_event_holds_a_place_the_caller_may_not_see(): void
    {
        $session = $this->eventSession();
        $seen = $this->area('Seen');
        $unseen = $this->area('Unseen');
        [, $all] = $this->seeingAdmin();
        [$admin, $as] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $this->seeOnly($admin, $seen);
        $path = '/api/v1/sessions/'.$session->public_id;
        $this->sendAccess($path, self::body([$seen, $unseen], [], 900, 900, true), $all)->assertStatus(200);
        $stored = fn (): array => [$this->fresh($session)->access_starts_before_seconds, $this->fresh($session)->access_ends_after_seconds];

        foreach (['access.startsBeforeSeconds' => [300, 900, true], 'access.endsAfterSeconds' => [900, 300, true], 'access.instructorFirstAtOutsideDoors' => [900, 900, false]] as $field => [$before, $after, $waits]) {
            $this->sendAccess($path, self::body([$seen, $unseen], [], $before, $after, $waits), $as)->assertStatus(422)
                ->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.fields', [$field => 'Nothing with this id could be found.']);
            $this->assertSame([900, 900], $stored(), $field.' is refused and changes nothing.');
        }
        $this->sendAccess($path, self::body([$seen], [], 900, 900, true), $as)->assertStatus(200);
        $this->sendAccess($path, self::body([$seen], [], 300, 900, true), $all)->assertStatus(200);
        $this->assertSame([300, 900], $stored(), 'Sent unchanged it passes, and a caller who sees every place changes it.');
    }

    public function test_a_lowered_limit_does_not_refuse_a_door_the_caller_may_not_see_sent_as_it_stands(): void
    {
        $session = $this->eventSession();
        $seen = $this->area('Seen');
        $unseen = $this->area('Unseen door');
        [, $all] = $this->seeingAdmin();
        [$admin, $as] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $this->seeOnly($admin, $seen);
        $path = '/api/v1/sessions/'.$session->public_id;
        $this->sendAccess($path, self::body([$seen, $unseen], [], 900, 900, true, [$unseen => 3600]), $all)->assertStatus(200);
        $this->settings->set(AccessSettings::DOOR_UNLOCK_MAX_SECONDS, 2700);

        $this->sendAccess($path, self::body([$seen, $unseen], [], 900, 900, true, [$unseen => 3600]), $as)->assertStatus(200)->assertJsonPath('access.areas.1.id', $unseen);

        $this->assertSame([$this->areaKey($unseen) => 3600], $this->unlocksOf($session), 'The time it cannot change is kept as it stands.');
        $this->sendAccess($path, self::body([$seen, $unseen], [], 900, 900, true, [$seen => 3600, $unseen => 3600]), $as)->assertStatus(400)
            ->assertJsonPath('error.fields', ['access.unlockAreas.0.unlockSeconds' => 'A door is kept unlocked for at most 45 minutes.']);
    }

    public function test_a_class_an_import_brings_published_keeps_no_door_unlocked_and_one_brought_as_a_draft_takes_its_programs(): void
    {
        [, $as] = $this->seeingAdmin();
        $door = $this->area('Door');
        $currency = $this->money(0)->currency;
        $programId = (string) $this->callOperationFromRead('POST', '/api/v1/programs', [
            'type' => 'class',
            'name' => 'Brought class '.$this->unknownId()->value,
            'lengthSeconds' => 3600,
            'pricingLevels' => [['memberPrice' => ['amount' => 0, 'currency' => $currency], 'nonmemberPrice' => ['amount' => 0, 'currency' => $currency]]],
            'access' => self::body([$door], [], 900, 900, true, [$door => 3600]),
        ], [...$as, 'Idempotency-Key' => 'program-'.$this->unknownId()->value])->assertStatus(201)->json('id');
        $instructor = $this->people->withSignIn();
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $this->stored(Program::class)->where('public_id', $programId)->firstOrFail(), $instructor));
        $book = $this->app->make(SessionRepository::class);
        $import = new Actor(origin: ActorOrigin::Import, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'importRun:test');
        $times = new SessionTimesInput($this->at(5), null);
        $bring = fn (bool $published): Session|Refusal => $this->app->make(ActorContext::class)->actingAs($import, static fn (): Session|Refusal => $book->bring(
            new SessionInput(['programId'], programId: $programId),
            new SessionPlaceInput(SessionPlaceType::Elsewhere, words: 'A hall'),
            $times,
            $published,
            [$instructor],
        ));

        $published = $bring(true);
        $draft = $bring(false);

        $this->assertInstanceOf(Session::class, $published);
        $this->assertInstanceOf(Session::class, $draft);
        $this->assertSame([], $this->unlocksOf($published), 'An import never unlocks a door.');
        $this->assertSame([$this->areaKey($door)], $book->accessOf([$published])[$published->id]->areaKeys, 'The rest of the program\'s access is taken.');
        $this->assertSame([$this->areaKey($door) => 3600], $this->unlocksOf($draft));
    }

    /**
     * Send what a session's registrations open as `access` of the session's change, alone.
     *
     * @param  string  $path  The session's path.
     * @param  array<string, mixed>  $access  The access, as the body holds it.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    private function sendAccess(string $path, array $access, array $headers = []): TestResponse
    {
        return $this->callOperationFromRead('PATCH', $path, ['access' => $access], $headers);
    }

    /**
     * The doors a session keeps unlocked, as stored: the seconds by the area's row key.
     *
     * @param  Session  $session  The session.
     * @return array<int, int>
     */
    private function unlocksOf(Session $session): array
    {
        /** @var array<int, int> */
        return $this->stored(SessionAccessArea::class)->where('session_id', $session->id)->whereNotNull('unlock_seconds')->pluck('unlock_seconds', 'area_id')->all();
    }

    /**
     * An admin who runs sessions and may see every area and tool, and the header that names them.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function seeingAdmin(): array
    {
        return $this->signedIn([...self::everyPermissionOf([Area::Events]), Permission::AccessAreaView, Permission::AccessToolView]);
    }

    /**
     * Give a person a role that sees areas and tools only inside one area.
     *
     * @param  Person  $person  The person.
     * @param  string  $areaId  The area.
     */
    private function seeOnly(Person $person, string $areaId): void
    {
        $this->grantPermissions($person, [Permission::AccessAreaView, Permission::AccessToolView], new GrantLimit(HoldingLimitType::Area, $areaId));
    }

    /**
     * A draft session of an event a week on, made through the fixture.
     */
    private function eventSession(): Session
    {
        return $this->sessions->event('Open shop', [$this->ground->category()], self::elsewhere(), $this->at(7), publish: false);
    }

    /**
     * An area at the top, made through its operation.
     *
     * @param  string  $name  The start of its name, which a random word follows.
     * @return string Its id.
     */
    private function area(string $name): string
    {
        $name .= ' '.$this->unknownId()->value;
        $id = (string) $this->callOperationFromRead('POST', '/api/v1/areas', ['name' => $name, 'parentId' => null], $this->builder)->assertStatus(201)->json('id');
        $this->names[$id] = $name;

        return $id;
    }

    /**
     * A tool, made through its operation.
     *
     * @param  string  $name  The start of its name, which a random word follows.
     * @param  ?string  $areaId  Its area; null for none.
     * @return string Its id.
     */
    private function tool(string $name, ?string $areaId = null): string
    {
        $name .= ' '.$this->unknownId()->value;
        $id = (string) $this->callOperationFromRead('POST', '/api/v1/tools', ['name' => $name, 'areaId' => $areaId], $this->builder)->assertStatus(201)->json('id');
        $this->names[$id] = $name;

        return $id;
    }

    /**
     * An area's row key.
     *
     * @param  string  $areaId  Its public id.
     */
    private function areaKey(string $areaId): int
    {
        return (int) DB::table('areas')->where('public_id', $areaId)->value('id');
    }

    /**
     * A tool's row key.
     *
     * @param  string  $toolId  Its public id.
     */
    private function toolKey(string $toolId): int
    {
        return (int) DB::table('tools')->where('public_id', $toolId)->value('id');
    }

    /**
     * The body of an access.
     *
     * @param  list<string>  $areaIds  The areas.
     * @param  list<array{0: string, 1: bool}>  $tools  Each tool with whether it waits for an instructor.
     * @param  int  $before  The seconds before.
     * @param  int  $after  The seconds after.
     * @param  bool  $outsideDoors  Whether an outside door waits.
     * @param  array<string, int>  $unlocks  The seconds each door is kept unlocked, by the area's id; none leaves the field out.
     * @return array<string, mixed>
     */
    private static function body(array $areaIds, array $tools, int $before, int $after, bool $outsideDoors, array $unlocks = []): array
    {
        $body = [
            'areaIds' => $areaIds,
            'tools' => array_map(static fn (array $tool): array => ['toolId' => $tool[0], 'instructorFirst' => $tool[1]], $tools),
            'startsBeforeSeconds' => $before,
            'endsAfterSeconds' => $after,
            'instructorFirstAtOutsideDoors' => $outsideDoors,
        ];
        if ($unlocks !== []) {
            $body['unlockAreas'] = array_map(static fn (string $areaId, int $seconds): array => ['areaId' => $areaId, 'unlockSeconds' => $seconds], array_keys($unlocks), array_values($unlocks));
        }

        return $body;
    }
}
