<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Areas\CreateAreaRequest;
use App\Http\Requests\Courses\ChangeCourseRequest;
use App\Http\Requests\Courses\CreateCourseRequest;
use App\Http\Requests\Tools\CreateToolRequest;
use App\Models\Events\Event;
use App\Models\Events\EventAccessArea;
use App\Models\Events\EventAccessTool;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use Database\Fixtures\MembershipFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;

/**
 * What a registration for an event lets its holder into (docs/design.md EVT-34, D122, R392, R412): an
 * admin who runs events sets it whole on an event, naming only areas and tools they may see; it is
 * answered on the managed event, audited, and refuses a field it does not declare, a bound passed, an event
 * it does not know and a canceled event. A class takes its course's when it is made and keeps it when the
 * course changes, an event started from another and a repeat take that event's, and a general event starts
 * with no place, a quarter of an hour either side and an outside door that waits.
 */
final class EventAccessTest extends EventsTestCase
{
    /** The form requests of the other parts these tests call, forgotten after each call. */
    private const array OTHER_FORM_REQUESTS = [CreateAreaRequest::class, CreateToolRequest::class, CreateCourseRequest::class, ChangeCourseRequest::class];

    /** @var array<string, string> The headers of an admin who makes areas and tools. */
    private array $builder = [];

    /** @var array<string, string> The name of each area and tool made, by its id. */
    private array $names = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        [, $this->builder] = $this->signedIn([Permission::AccessAreaManage, Permission::AccessToolManage]);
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
        $event = $this->generalEvent();
        $front = $this->area('Front door');
        $shop = $this->area('Shop');
        $saw = $this->tool('Saw');
        $lathe = $this->tool('Lathe');
        $path = '/api/v1/events/'.$event->public_id.'/access';

        $response = $this->callOperationFromRead('PUT', $path, self::body([$shop, $front], [[$saw, false], [$lathe, true]], 600, 1800, false), $as)->assertStatus(200);

        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['id', 'etag', 'title', 'whoCanCome', 'meetings', 'whole', 'description', 'type', 'categories', 'place', 'registration', 'seats', 'prices', 'priceFor', 'asks', 'waiverAsked', 'dateOfBirthAsked', 'over', 'started', 'terms', 'yours', 'guestLimit', 'requiredCertifications', 'grantedCertifications', 'waitlistMode', 'instructors', 'registeredCount', 'registeredGuestCount', 'rosterType', 'state', 'private', 'onlineLink', 'lengthSeconds', 'recordedAt', 'createdAt', 'publishedAt', 'firstOfRunId', 'runEndsOn', 'access', 'waitlistModeOwn', 'instructorsNotCertified', 'mayTakeAttendance', 'listings'], array_keys((array) $response->json()));
        $response->assertJsonPath('access', [
            'areas' => [['id' => $front, 'name' => $this->names[$front]], ['id' => $shop, 'name' => $this->names[$shop]]],
            'tools' => [['tool' => ['id' => $lathe, 'name' => $this->names[$lathe]], 'instructorFirst' => true], ['tool' => ['id' => $saw, 'name' => $this->names[$saw]], 'instructorFirst' => false]],
            'startsBeforeSeconds' => 600,
            'endsAfterSeconds' => 1800,
            'instructorFirstAtOutsideDoors' => false,
        ]);
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)->assertJsonPath('access', $response->json('access'));
        $entries = DB::table('audit_entries')->where('operation_id', 'setEventAccess')->where('actor_person_id', $admin->public_id)->get();
        $actions = array_count_values($entries->pluck('action')->all());
        ksort($actions);
        $this->assertSame(['created' => 4, 'updated' => 1], ApiTestCase::withoutTags($actions), 'Two areas and two tools added, and the event\'s window changed.');

        $before = $this->auditEntries();
        $this->callOperationFromRead('PUT', $path, self::body([$front, $shop], [[$lathe, true], [$saw, false]], 600, 1800, false), $as)->assertStatus(200);
        $this->assertSame($before, $this->auditEntries(), 'The same access in another order writes nothing.');

        $this->callOperationFromRead('PUT', $path, self::body([$front], [[$saw, true]], 0, 7200, true), $as)->assertStatus(200)
            ->assertJsonPath('access.areas', [['id' => $front, 'name' => $this->names[$front]]])
            ->assertJsonPath('access.tools', [['tool' => ['id' => $saw, 'name' => $this->names[$saw]], 'instructorFirst' => true]])
            ->assertJsonPath('access.startsBeforeSeconds', 0)->assertJsonPath('access.endsAfterSeconds', 7200)->assertJsonPath('access.instructorFirstAtOutsideDoors', true);
        $this->assertSame(1, $this->stored(EventAccessArea::class)->where('event_id', $event->id)->count());
        $this->assertSame([true], $this->stored(EventAccessTool::class)->where('event_id', $event->id)->pluck('instructor_first')->all());

        $this->callOperationFromRead('PUT', $path, self::body([], [], 900, 900, true), $as)->assertStatus(200)->assertJsonPath('access.areas', [])->assertJsonPath('access.tools', []);
        $this->assertSame(0, $this->stored(EventAccessArea::class)->where('event_id', $event->id)->count() + $this->stored(EventAccessTool::class)->where('event_id', $event->id)->count());
    }

    public function test_a_place_the_caller_may_not_see_is_refused_as_one_that_does_not_exist(): void
    {
        $event = $this->generalEvent();
        $seen = $this->area('Seen');
        $unseen = $this->area('Unseen');
        $unseenTool = $this->tool('Unseen tool', $unseen);
        $retired = $this->area('Retired');
        $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$retired, null, $this->builder)->assertSuccessful();
        [$admin, $as] = $this->signedIn([Permission::EventsEventManage, Permission::EventsEventViewAll]);
        $this->seeOnly($admin, $seen);
        $path = '/api/v1/events/'.$event->public_id.'/access';

        $this->callOperationFromRead('PUT', $path, self::body([$seen], [], 900, 900, true), $as)->assertStatus(200)->assertJsonPath('access.areas.0.id', $seen);
        $refusals = [];
        foreach ([$unseen, $retired, $this->unknownId()->value] as $areaId) {
            $refusals[] = $this->callOperationFromRead('PUT', $path, self::body([$seen, $areaId], [], 900, 900, true), $as)->assertStatus(422)->json('error');
        }
        $this->assertSame('unknownReference', $refusals[0]['code']);
        $this->assertSame([$refusals[0], $refusals[0]], [$refusals[1], $refusals[2]], 'An area not seen, a retired one and none answer alike.');
        $this->assertSame(['areaIds.1'], array_keys((array) $refusals[0]['fields']));
        $this->callOperationFromRead('PUT', $path, self::body([], [[$unseenTool, true]], 900, 900, true), $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['tools.0.toolId']]]);
        [, $blind] = $this->signedIn([Permission::EventsEventManage, Permission::EventsEventViewAll]);
        $this->callOperationFromRead('PUT', $path, self::body([$seen], [], 900, 900, true), $blind)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');

        $this->assertSame([$this->areaKey($seen)], $this->stored(EventAccessArea::class)->where('event_id', $event->id)->pluck('area_id')->all());
    }

    public function test_a_member_in_good_standing_who_sees_tools_in_one_area_names_no_tool_elsewhere_on_a_class_or_a_course(): void
    {
        $event = $this->generalEvent();
        $seen = $this->area('Seen');
        $unseen = $this->area('Unseen');
        $seenTool = $this->tool('Seen tool', $seen);
        $unseenTool = $this->tool('Unseen tool', $unseen);
        $loose = $this->tool('Tool in no area');
        [$admin, $as] = $this->signedIn([Permission::EventsEventManage, Permission::EventsEventViewAll, Permission::EventsCourseManage, Permission::EventsCourseView]);
        $this->seeOnly($admin, $seen);
        $this->app->make(MembershipFixture::class)->inGoodStanding(null, $admin);
        $path = '/api/v1/events/'.$event->public_id.'/access';

        $this->callOperationFromRead('PUT', $path, self::body([], [[$seenTool, false]], 900, 900, true), $as)->assertStatus(200)->assertJsonPath('access.tools.0.tool.id', $seenTool);
        foreach ([$unseenTool, $loose] as $toolId) {
            $this->callOperationFromRead('PUT', $path, self::body([], [[$toolId, false]], 900, 900, true), $as)->assertStatus(422)
                ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['tools.0.toolId']]]);
            $this->callOperationFromRead('POST', '/api/v1/courses', [
                'name' => 'Course '.$this->unknownId()->value,
                'lengthSeconds' => 3600,
                'access' => self::body([], [[$toolId, false]], 900, 900, true),
            ], [...$as, 'Idempotency-Key' => 'course-'.$this->unknownId()->value])->assertStatus(422)
                ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['access.tools.0.toolId']]]);
        }
        $this->assertSame([$this->toolKey($seenTool)], $this->stored(EventAccessTool::class)->where('event_id', $event->id)->pluck('tool_id')->all(), 'Seeing every tool by standing names none on a class.');
    }

    public function test_an_input_it_does_not_take_is_refused_and_changes_nothing(): void
    {
        [, $as] = $this->seeingAdmin();
        $event = $this->generalEvent();
        $area = $this->area('Door');
        $tool = $this->tool('Drill');
        $path = '/api/v1/events/'.$event->public_id.'/access';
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
            $this->callOperationFromRead('PUT', $path, $body, $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
        $left = $whole;
        unset($left['tools']);
        $this->callOperationFromRead('PUT', $path, $left, $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['tools']]]);

        $this->assertSame(0, $this->stored(EventAccessArea::class)->where('event_id', $event->id)->count());
        $this->assertSame(900, $this->fresh($event)->access_starts_before_seconds);
    }

    public function test_an_unknown_event_is_not_found_a_canceled_one_is_refused_and_a_caller_without_the_permission_or_the_scope_is_refused(): void
    {
        [, $as] = $this->seeingAdmin();
        [, $viewer] = $this->signedIn([Permission::EventsEventViewAll, Permission::AccessAreaView]);
        $event = $this->generalEvent();
        $area = $this->area('Door');
        $body = self::body([$area], [], 900, 900, true);

        $this->callOperationFromRead('PUT', '/api/v1/events/'.$this->unknownId()->value.'/access', $body, $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/access', $body, $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/access', $body)->assertStatus(401);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/cancellation', ['reason' => 'No teacher.'], $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/access', $body, $as)->assertStatus(409)->assertJsonPath('error.code', 'eventCanceled');

        $this->assertSame(0, $this->stored(EventAccessArea::class)->where('event_id', $event->id)->count());
    }

    public function test_a_class_takes_its_courses_access_when_it_is_made_and_keeps_it_when_the_course_changes(): void
    {
        [, $as] = $this->seeingAdmin();
        $door = $this->area('Classroom door');
        $other = $this->area('Other door');
        $laser = $this->tool('Laser');
        $course = $this->callOperationFromRead('POST', '/api/v1/courses', [
            'name' => 'Laser class '.$this->unknownId()->value,
            'lengthSeconds' => 3600,
            'access' => self::body([$door], [[$laser, false]], 1200, 300, false),
        ], [...$as, 'Idempotency-Key' => 'course-'.$this->unknownId()->value])->assertStatus(201);
        $access = $course->json('access');
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->json('id'), ['access' => self::body([$door, $this->unknownId()->value], [], 0, 0, true)], $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['access.areaIds.1']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->json('id'), ['access' => ['areaIds' => [$door]]], $as)->assertStatus(400)
            ->assertJsonStructure(['error' => ['fields' => ['access.tools', 'access.startsBeforeSeconds']]]);
        $this->callOperation('GET', '/api/v1/courses/'.$course->json('id'), headers: $as)->assertStatus(200)->assertJsonPath('access', $access);

        $class = $this->callOperationFromRead('POST', '/api/v1/events', ['courseId' => $course->json('id'), 'meetings' => [['startsAt' => self::iso($this->at(4))]]], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201);
        $class->assertJsonPath('access', $access)->assertJsonPath('access.areas.0.id', $door)->assertJsonPath('access.tools.0.instructorFirst', false)->assertJsonPath('access.startsBeforeSeconds', 1200);
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->json('id'), ['access' => self::body([$other], [], 0, 0, true)], $as)->assertStatus(200)
            ->assertJsonPath('access.areas.0.id', $other)->assertJsonPath('access.tools', []);

        $this->callOperation('GET', '/api/v1/events/'.$class->json('id'), headers: $as)->assertStatus(200)->assertJsonPath('access', $access);
        $later = $this->callOperationFromRead('POST', '/api/v1/events', ['courseId' => $course->json('id')], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201);
        $later->assertJsonPath('access.areas.0.id', $other)->assertJsonPath('access.startsBeforeSeconds', 0);
    }

    public function test_an_event_started_from_another_and_a_repeat_take_that_events_access_and_a_general_event_starts_with_none(): void
    {
        [, $as] = $this->seeingAdmin();
        $event = $this->generalEvent();
        $area = $this->area('Hall');
        $tool = $this->tool('Press');
        $set = $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/access', self::body([$area], [[$tool, true]], 300, 600, false), $as)->assertStatus(200)->json('access');

        $this->callOperationFromRead('POST', '/api/v1/events', ['fromEventId' => $event->public_id], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201)->assertJsonPath('access', $set);
        $repeats = $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/repeats', ['pattern' => 'everyWeeks', 'weeks' => 1, 'times' => 2], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201);
        $this->assertSame([$set, $set], array_column((array) $repeats->json('items'), 'access'));
        $category = $this->ground->category();

        $this->callOperationFromRead('POST', '/api/v1/events', ['title' => 'Fresh', 'categoryIds' => [$category->id]], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201)
            ->assertJsonPath('access', ['areas' => [], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true]);
    }

    /**
     * An admin who runs events and may see every area and tool, and the header that names them.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function seeingAdmin(): array
    {
        return $this->signedIn([Permission::EventsEventManage, Permission::EventsEventViewAll, Permission::EventsCourseManage, Permission::EventsCourseView, Permission::AccessAreaView, Permission::AccessToolView]);
    }

    /**
     * Give a person a role that sees areas and tools only inside one area.
     *
     * @param  Person  $person  The person.
     * @param  string  $areaId  The area.
     */
    private function seeOnly(Person $person, string $areaId): void
    {
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = $area === Area::Access ? Level::View : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Sees one area '.$this->unknownId()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system(), new HoldingLimit(HoldingLimitType::Area, $areaId)));
    }

    /**
     * A general event a week on, with a meeting, made through the fixture.
     */
    private function generalEvent(): Event
    {
        return $this->events->event('Open shop', [$this->ground->category()], self::elsewhere(), $this->at(7), publish: false);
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
     * @return array<string, mixed>
     */
    private static function body(array $areaIds, array $tools, int $before, int $after, bool $outsideDoors): array
    {
        return [
            'areaIds' => $areaIds,
            'tools' => array_map(static fn (array $tool): array => ['toolId' => $tool[0], 'instructorFirst' => $tool[1]], $tools),
            'startsBeforeSeconds' => $before,
            'endsAfterSeconds' => $after,
            'instructorFirstAtOutsideDoors' => $outsideDoors,
        ];
    }
}
