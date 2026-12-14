<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventRegistration;
use App\Http\Requests\Places\SetAgeLinesRequest;
use App\Models\Areas\Area as AreaRecord;
use App\Models\Areas\AreaAgeLine;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\Courses\CourseAccessArea;
use App\Models\Events\Event;
use App\Models\Events\EventAccessArea;
use App\Models\Events\EventMeeting;
use App\Models\Events\EventMeetingArea;
use App\Services\Courses\Courses;
use App\Services\Events\EventRepository;
use App\Support\Courses\CourseChange;
use App\Support\Events\EventAccess;
use Carbon\CarbonImmutable;
use Database\Fixtures\CourseFixture;
use Database\Fixtures\EventCategoryFixture;
use Database\Fixtures\EventFixture;
use Database\Fixtures\RegistrationFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Certifications\CertificationsTestCase;

/**
 * Retiring an area moves what uses it besides what is inside it (docs/design.md ACC-29, EVT-25, EVT-34,
 * EVT-39, CERT-1, AGE-4), the clock stopped: every coming event held in it is held in the area that takes
 * it, its meetings kept, a series under way included, a published one announced with its reason; every
 * coming event and every course whose access opens it opens that area once, the retired area's door kept
 * unlocked turned off and nothing of it carried to the taker's doors; every
 * certification managed from it is managed from there; and that area takes, band by band, the stricter
 * age line. All of it moves in one act with the areas, tools and hardware, each audited as the retiring's,
 * and a past event, a canceled one, a retired course and a retired certification stay where they were.
 * Without an area to take them, each of these is still a use, and age lines alone are not. A double
 * booking at the area that takes an event moves nothing until it is allowed. Each type asks what its
 * move by hand asks, and nothing moves without it: a certification that carries permissions within its
 * area moves only for a global admin. The preview names what would move.
 */
final class RetireAreaUsesTest extends CertificationsTestCase
{
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        $this->now = CarbonImmutable::now()->utc()->startOfDay()->addDay()->setTime(12, 0);
        $this->travelTo($this->now);
        parent::setUp();
    }

    /**
     * Call an operation, forgetting this test's form request after it.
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
        $this->app->forgetInstance(SetAgeLinesRequest::class);

        return $response;
    }

    public function test_coming_events_access_certifications_and_stricter_age_lines_move_in_one_act_and_what_was_stays(): void
    {
        $admin = $this->everything();
        $shop = $this->area($admin['headers']);
        $target = $this->area($admin['headers']);
        $elsewhere = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $shop);
        $series = $this->event($shop, $this->now->addDays(1), 2);
        $draft = $this->event($shop, $this->now->addDays(10), 1, false);
        $past = $this->event($shop, $this->now->addDays(2));
        $canceled = $this->event($shop, $this->now->addDays(12));
        $this->assertInstanceOf(Event::class, $this->app->make(EventRepository::class)->cancel($canceled, 'Called off.'));
        $opening = $this->event($elsewhere, $this->now->addDays(14));
        $this->setAccess($opening, [$shop => 600, $target => 300, $elsewhere => null]);
        $openingShopOnly = $this->event($elsewhere, $this->now->addDays(15));
        $this->setAccess($openingShopOnly, [$shop => null, $elsewhere => 600]);
        $unlocking = $this->event($elsewhere, $this->now->addDays(16));
        $this->setAccess($unlocking, [$shop => 1800]);
        $course = $this->courseOpening([$shop => null, $target => 900]);
        $unlockingCourse = $this->courseOpening([$shop => 1800]);
        $retiredCourse = $this->courseOpening([$shop => null]);
        $this->app->make(Courses::class)->retire($retiredCourse);
        $certification = $this->certification($admin['headers'], ['areaId' => $shop]);
        $retiredCertification = $this->certification($admin['headers'], ['areaId' => $shop]);
        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$retiredCertification, headers: $admin['headers'])->assertStatus(200);
        $this->setLines($admin['headers'], $shop, [16 => 'withGuardian', 18 => 'notAtAll']);
        $this->setLines($admin['headers'], $target, [0 => 'notAtAll', 16 => 'notAtAll']);
        $this->travelTo($this->now->addDays(5));
        // Signed in again, days on.
        $admin = $this->everything();
        $this->hooks->announced = [];

        $retired = $this->retire($admin['headers'], $shop, $target)->assertStatus(200);

        $this->assertRespondsAsDeclared($retired);
        $this->assertSame($target, $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->json('area.id'), 'With the tool, in one act.');
        $lastOfSeries = $this->stored(EventMeeting::class)->where('event_id', $series->id)->orderByDesc('starts_at')->firstOrFail();
        $this->assertSame([$this->key($target), $this->key($target)], [$this->stored(EventMeetingArea::class)->where('event_meeting_id', $lastOfSeries->id)->value('area_id'), $this->firstAreaKey($draft)], 'A series under way, its meeting to come, and a draft are held there.');
        $this->assertSame($this->key($shop), $this->firstAreaKey($series), 'The meeting of the series that has ended keeps where it was held.');
        $this->assertSame([$this->key($shop), $this->key($shop)], [$this->firstAreaKey($past), $this->firstAreaKey($canceled)], 'A past and a canceled event keep where they were.');
        $this->assertSame(2, $this->stored(EventMeeting::class)->where('event_id', $series->id)->count(), 'Its meetings are kept.');
        $this->assertSame('Held in '.$this->nameOf($target).' now: '.$this->nameOf($shop).' was retired.', $this->fresh($series)->move_reason);
        $this->assertSame([['eventId' => $series->public_id]], array_map(static fn (array $details): array => ['eventId' => $details['eventId'] ?? null], $this->announced(HookName::EventChanged)), 'The published event alone is announced.');
        $this->assertEqualsCanonicalizing([$this->key($target) => 300, $this->key($elsewhere) => null], $this->eventUnlocks($opening), 'Once, the taker keeping its own time and the retired area\'s turned off.');
        $this->assertEqualsCanonicalizing([$this->key($target) => null, $this->key($elsewhere) => 600], $this->eventUnlocks($openingShopOnly), 'An access with no unlock at the retired area keeps the rest as it was.');
        $this->assertSame([$this->key($target) => null], $this->eventUnlocks($unlocking), 'The door kept unlocked is turned off on the move.');
        $this->assertSame([$this->key($target) => 900], $this->courseUnlocks($course));
        $this->assertSame([$this->key($target) => null], $this->courseUnlocks($unlockingCourse), 'So is a course\'s.');
        $this->assertSame([$this->key($shop) => null], $this->courseUnlocks($retiredCourse), 'A retired course stays.');
        $this->assertSame([$this->key($target), $this->key($shop)], [$this->certificationArea($certification), $this->certificationArea($retiredCertification)]);
        $this->assertSame([0 => 'notAtAll', 16 => 'notAtAll', 18 => 'notAtAll'], $this->linesOf($target), 'Band by band, the stricter.');
        $movedRows = [
            'the series' => $this->rowsNaming($series, $target),
            'the draft' => $this->rowsNaming($draft, $target),
            'the certification' => [$certification],
            'the tool' => [$tool],
            'the event\'s access' => $this->stored(EventAccessArea::class)->where('event_id', $openingShopOnly->id)->where('area_id', $this->key($target))->pluck('public_id')->all(),
            'the course\'s access' => $this->stored(CourseAccessArea::class)->where('course_id', $unlockingCourse->id)->pluck('public_id')->all(),
            'the age lines' => $this->stored(AreaAgeLine::class)->where('area_id', $this->key($target))->pluck('public_id')->all(),
        ];
        foreach ($movedRows as $what => $ids) {
            $this->assertNotSame([], $ids, $what);
            $this->assertGreaterThan(0, DB::table('audit_entries')->whereIn('record_public_id', $ids)->where('operation_id', 'retireArea')->count(), 'Each move is audited as the retiring\'s: '.$what.'.');
        }
        $this->assertSame(0, DB::table('audit_entries')->where('record_public_id', $past->public_id)->where('operation_id', 'retireArea')->count());
    }

    public function test_without_an_area_to_take_them_each_use_is_still_in_use_and_age_lines_alone_are_not(): void
    {
        $admin = $this->everything();
        $other = $this->area($admin['headers']);
        $uses = [
            'a coming event held in it' => fn (string $area): Event => $this->event($area, $this->now->addDays(3)),
            'a coming event whose access opens it' => fn (string $area): null => $this->setAccess($this->event($other, $this->now->addDays(3)), [$area => null]),
            'a course whose access opens it' => fn (string $area): Course => $this->courseOpening([$area => null]),
            'a certification managed from it' => fn (string $area): string => $this->certification($admin['headers'], ['areaId' => $area]),
        ];
        foreach ($uses as $case => $use) {
            $area = $this->area($admin['headers']);
            $use($area);
            $refused = $this->retire($admin['headers'], $area)->assertStatus(422)->assertJsonPath('error.code', 'stillInUse');
            $this->assertSame('Something still uses this area. Choose the area that takes it, and delete it again.', $refused->json('error.message'), $case);
            $this->assertTrue($this->callOperation('GET', '/api/v1/areas/'.$area.'/retirementPreview', headers: $admin['headers'])->json('moveToNeeded'), $case);
        }
        $lined = $this->area($admin['headers']);
        $this->setLines($admin['headers'], $lined, [18 => 'notAtAll']);
        $this->assertFalse($this->callOperation('GET', '/api/v1/areas/'.$lined.'/retirementPreview', headers: $admin['headers'])->json('moveToNeeded'));
        $this->assertNotNull($this->retire($admin['headers'], $lined)->assertStatus(200)->json('retiredAt'));
        $this->assertSame([18 => 'notAtAll'], $this->linesOf($lined), 'Its lines stay on it.');
    }

    public function test_a_double_booking_at_the_area_that_takes_an_event_moves_nothing_until_it_is_allowed_and_nothing_is_written_where_the_taker_is_as_strict(): void
    {
        $admin = $this->everything();
        $shop = $this->area($admin['headers']);
        $target = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $shop);
        $moved = $this->event($shop, $this->now->addDays(3));
        $this->event($target, $this->now->addDays(3)->addHour());
        $this->setLines($admin['headers'], $shop, [18 => 'withGuardian']);
        $this->setLines($admin['headers'], $target, [18 => 'notAtAll']);

        $rowsBefore = $this->stored(AreaAgeLine::class)->where('area_id', $this->key($target))->orderBy('id')->get(['id', 'line', 'updated_at'])->toArray();

        $clash = $this->retire($admin['headers'], $shop, $target)->assertStatus(409)->assertJsonPath('error.code', 'areaClash');
        $this->assertRespondsAsDeclared($clash);
        $this->assertSame($shop, $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->json('area.id'), 'Nothing moves.');
        $this->assertSame($this->key($shop), $this->firstAreaKey($moved));
        $this->assertNull($this->callOperation('GET', '/api/v1/areas/'.$shop, headers: $admin['headers'])->json('retiredAt'));

        $this->retire($admin['headers'], $shop, $target, '&allowDoubleBooking=true')->assertStatus(200);
        $this->assertSame($this->key($target), $this->firstAreaKey($moved), 'Saved anyway, the double booking stands.');
        $this->assertSame($rowsBefore, $this->stored(AreaAgeLine::class)->where('area_id', $this->key($target))->orderBy('id')->get(['id', 'line', 'updated_at'])->toArray(), 'The taker is as strict: no line is written.');
    }

    public function test_each_type_asks_the_permission_its_own_move_asks_and_nothing_moves_without_it(): void
    {
        $admin = $this->everything();
        $access = ['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit'];
        $cases = [
            'events.event.edit' => [fn (string $area): Event => $this->event($area, $this->now->addDays(3)), $access],
            'events.course.edit' => [fn (string $area): Course => $this->courseOpening([$area => null]), $access],
            'certifications.certification.edit' => [fn (string $area): string => $this->certification($admin['headers'], ['areaId' => $area]), $access],
        ];
        $other = $this->area($admin['headers']);
        $cases['events.event.edit, for the access'] = [fn (string $area): null => $this->setAccess($this->event($other, $this->now->addDays(3)), [$area => null]), $access];
        foreach ($cases as $missing => [$use, $given]) {
            $area = $this->area($admin['headers']);
            $target = $this->area($admin['headers']);
            $tool = $this->tool($admin['headers'], $area);
            $use($area);
            $key = $this->keyWith($admin['headers'], [...$given, 'access.tool.create', 'access.tool.delete', 'access.tool.edit']);
            $refused = $this->retire($key, $area, $target)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', explode(',', $missing)[0]);
            $this->assertRespondsAsDeclared($refused);
            $this->assertSame($area, $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->json('area.id'), $missing);
            $this->assertNull($this->callOperation('GET', '/api/v1/areas/'.$area, headers: $admin['headers'])->json('retiredAt'), $missing);
        }
        $area = $this->area($admin['headers']);
        $target = $this->area($admin['headers']);
        $this->event($area, $this->now->addDays(3));
        $this->retire($this->keyWith($admin['headers'], [...$access, 'events.event.cancel', 'events.event.create', 'events.event.edit', 'events.event.publish', 'events.event.repeat', 'events.eventArea.view', 'events.eventChangeRequestList.view', 'events.eventPublisher.edit']), $area, $target)->assertStatus(200);
    }

    public function test_a_certification_and_age_lines_moved_ask_the_reauthentication_their_moves_declare(): void
    {
        $admin = $this->everything();
        $target = $this->area($admin['headers']);
        $managed = $this->area($admin['headers']);
        $certification = $this->certification($admin['headers'], ['areaId' => $managed]);
        $lined = $this->area($admin['headers']);
        $this->setLines($admin['headers'], $lined, [18 => 'notAtAll']);
        $plain = $this->area($admin['headers']);
        $this->event($plain, $this->now->addDays(3));

        $this->reauthentications->given = false;
        $this->retire($admin['headers'], $managed, $target)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->retire($admin['headers'], $lined, $target)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame([], $this->linesOf($target));
        $this->retire($admin['headers'], $plain, $target)->assertStatus(200);
        $this->reauthentications->given = true;
        $this->retire($admin['headers'], $managed, $target)->assertStatus(200);
        $this->assertSame($this->key($target), $this->certificationArea($certification));
    }

    public function test_the_preview_names_each_part_counts_what_the_caller_may_not_read_and_moves_nothing(): void
    {
        $admin = $this->everything();
        $shop = $this->area($admin['headers']);
        $other = $this->area($admin['headers']);
        $room = $this->area($admin['headers'], $shop);
        $tool = $this->tool($admin['headers'], $shop);
        $reader = $this->addReader($admin['headers']);
        $this->locate($admin['headers'], $reader['id'], 'area', $shop)->assertStatus(200);
        $later = $this->event($shop, $this->now->addDays(9), registration: EventRegistration::Here);
        $sooner = $this->event($shop, $this->now->addDays(2), registration: EventRegistration::Here);
        $people = $this->people;
        $registrant = $people->person();
        $this->app->make(RegistrationFixture::class)->byAdmin($sooner, $registrant, $people->person());
        $this->app->make(RegistrationFixture::class)->byAdmin($sooner, $people->person(), $people->person());
        $this->app->make(RegistrationFixture::class)->byAdmin($later, $registrant, $people->person());
        $draft = $this->event($shop, $this->now->addDays(4), 1, false);
        $opening = $this->event($other, $this->now->addDays(3));
        $this->setAccess($opening, [$shop => 900]);
        $plainOpening = $this->event($other, $this->now->addDays(5));
        $this->setAccess($plainOpening, [$shop => null]);
        $course = $this->courseOpening([$shop => 600]);
        $certification = $this->certification($admin['headers'], ['areaId' => $shop]);
        $this->setLines($admin['headers'], $shop, [18 => 'notAtAll']);

        $preview = $this->callOperation('GET', '/api/v1/areas/'.$shop.'/retirementPreview', headers: $admin['headers'])->assertStatus(200);
        $this->assertRespondsAsDeclared($preview);
        $this->assertTrue($preview->json('moveToNeeded'));
        $this->assertSame([1, [$room]], [$preview->json('areas.total'), array_column((array) $preview->json('areas.items'), 'id')]);
        $this->assertSame([[$tool], [$reader['id']]], [array_column((array) $preview->json('tools.items'), 'id'), array_column((array) $preview->json('hardware.items'), 'id')]);
        $this->assertSame([3, [$sooner->public_id, $draft->public_id, $later->public_id]], [$preview->json('comingEvents.total'), array_column((array) $preview->json('comingEvents.items'), 'id')], 'By the next meeting.');
        $this->assertSame(self::iso($this->now->addDays(2)), $preview->json('comingEvents.items.0.nextMeetingStart'));
        $this->assertEqualsCanonicalizing([$opening->public_id, $plainOpening->public_id], array_column((array) $preview->json('eventAccess.items'), 'id'));
        $this->assertSame([[$course->public_id], [$certification]], [array_column((array) $preview->json('courseAccess.items'), 'id'), array_column((array) $preview->json('certifications.items'), 'id')]);
        $this->assertSame([1, [$opening->public_id], 1, [$course->public_id]], [$preview->json('eventUnlocksTurnedOff.total'), array_column((array) $preview->json('eventUnlocksTurnedOff.items'), 'id'), $preview->json('courseUnlocksTurnedOff.total'), array_column((array) $preview->json('courseUnlocksTurnedOff.items'), 'id')], 'Each door kept unlocked that the move turns off, and not an access with none.');
        $this->assertSame([2, 2], [$preview->json('notifiedEvents'), $preview->json('notifiedPeople')], 'The published events moved, and the people registered for them, each once; not the draft.');
        $this->assertSame([['fromAge' => 18, 'line' => 'notAtAll']], self::withoutTags($preview->json('ageLines')));

        $viewer = $this->admin(self::everyPermissionOf([Area::Access]));
        $seen = $this->callOperation('GET', '/api/v1/areas/'.$shop.'/retirementPreview', headers: $viewer['headers'])->assertStatus(200);
        $this->assertSame([3, [$sooner->public_id, $later->public_id]], [$seen->json('comingEvents.total'), array_column((array) $seen->json('comingEvents.items'), 'id')], 'A draft is counted, not named, to one who does not read every event.');
        $this->assertSame([1, [$course->public_id], 1, [], 1, [$course->public_id]], [$seen->json('courseAccess.total'), array_column((array) $seen->json('courseAccess.items'), 'id'), $seen->json('certifications.total'), $seen->json('certifications.items'), $seen->json('courseUnlocksTurnedOff.total'), array_column((array) $seen->json('courseUnlocksTurnedOff.items'), 'id')], 'A course not retired is named to anyone, as reading one answers it; a certification is counted, not named.');
        $this->assertNull($this->callOperation('GET', '/api/v1/areas/'.$shop, headers: $admin['headers'])->json('retiredAt'), 'Nothing is written.');

        $empty = $this->area($admin['headers']);
        $this->assertFalse($this->callOperation('GET', '/api/v1/areas/'.$empty.'/retirementPreview', headers: $admin['headers'])->json('moveToNeeded'));
        $this->retire($admin['headers'], $shop, $other)->assertStatus(200);
        $gone = $this->callOperation('GET', '/api/v1/areas/'.$shop.'/retirementPreview', headers: $admin['headers'])->assertStatus(200);
        $this->assertSame([false, 0, [], 0, []], [$gone->json('moveToNeeded'), $gone->json('comingEvents.total'), $gone->json('comingEvents.items'), $gone->json('certifications.total'), $gone->json('ageLines')], 'A retired area moves nothing.');
        $this->callOperation('GET', '/api/v1/areas/'.$shop.'/retirementPreview', headers: $this->admin([Permission::AccessAreaView])['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_the_preview_reads_in_a_number_of_statements_that_does_not_grow_with_what_would_move(): void
    {
        $admin = $this->everything();
        $counts = [];
        $statements = 0;
        DB::listen(static function () use (&$statements): void {
            $statements++;
        });
        foreach ([1, 3] as $each) {
            $shop = $this->area($admin['headers']);
            $other = $this->area($admin['headers']);
            for ($one = 0; $one < $each; $one++) {
                $this->area($admin['headers'], $shop);
                $this->tool($admin['headers'], $shop);
                $this->event($shop, $this->now->addDays(2 + $one));
                $this->setAccess($this->event($other, $this->now->addDays(2 + $one)), [$shop => null]);
                $this->courseOpening([$shop => null]);
                $this->certification($admin['headers'], ['areaId' => $shop]);
            }
            $this->callOperation('GET', '/api/v1/areas/'.$shop.'/retirementPreview', headers: $admin['headers'])->assertStatus(200);
            $statements = 0;
            $this->callOperation('GET', '/api/v1/areas/'.$shop.'/retirementPreview', headers: $admin['headers'])->assertStatus(200);
            $counts[] = $statements;
        }
        $this->assertSame($counts[0], $counts[1], 'Three of each cost what one of each does.');
    }

    public function test_a_holder_of_a_certification_that_carries_permissions_within_the_retired_area_reaches_the_area_that_takes_it(): void
    {
        $admin = $this->everything();
        $shop = $this->area($admin['headers']);
        $target = $this->area($admin['headers']);
        $certification = $this->certification($admin['headers'], ['areaId' => $shop]);
        $this->callOperationFromRead('PUT', '/api/v1/certifications/'.$certification.'/permissions', ['permissions' => [Permission::AccessAreaView->value, Permission::AccessToolView->value], 'within' => 'area'], $admin['headers'])->assertStatus(200);
        $holder = $this->callers->signedIn();
        $this->grant($admin['headers'], $holder['person'], $certification)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/areas/'.$shop, headers: $holder['headers'])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/areas/'.$target, headers: $holder['headers'])->assertStatus(403);

        $this->retire($admin['headers'], $shop, $target)->assertStatus(200);

        $this->callOperation('GET', '/api/v1/areas/'.$target, headers: $holder['headers'])->assertStatus(200);
    }

    public function test_an_admin_who_is_not_a_global_admin_cannot_move_a_certification_that_carries_permissions_within_its_area(): void
    {
        $admin = $this->everything();
        $shop = $this->area($admin['headers']);
        $target = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $shop);
        $certification = $this->certification($admin['headers'], ['areaId' => $shop]);
        $this->callOperationFromRead('PUT', '/api/v1/certifications/'.$certification.'/permissions', ['permissions' => [Permission::AccessAreaView->value, Permission::AccessToolView->value], 'within' => 'area'], $admin['headers'])->assertStatus(200);
        $steward = $this->admin(self::everyPermissionARoleCanBeGranted());

        $refused = $this->retire($steward['headers'], $shop, $target)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.globalAdmin');

        $this->assertRespondsAsDeclared($refused);
        $this->assertSame([$this->key($shop), $shop], [$this->certificationArea($certification), $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->json('area.id')], 'Nothing moves.');
        $this->assertNull($this->callOperation('GET', '/api/v1/areas/'.$shop, headers: $admin['headers'])->json('retiredAt'));
    }

    public function test_a_retired_area_on_one_row_of_several_moves_that_row_alone_and_an_ended_meeting_keeps_it(): void
    {
        $admin = $this->everything();
        $shop = $this->area($admin['headers']);
        $classroom = $this->area($admin['headers']);
        $target = $this->area($admin['headers']);
        $events = $this->app->make(EventFixture::class);
        $series = $events->event('Event '.$this->ids->next()->value, [$this->app->make(EventCategoryFixture::class)->category()], EventFixture::areaById($classroom, $shop), $this->now->subDays(2)->toDateTimeImmutable(), ['registration' => EventRegistration::None], minutes: 120, meetings: 2);
        $rows = fn (): array => array_map(
            fn (EventMeeting $meeting): array => $this->stored(EventMeetingArea::class)->where('event_meeting_id', $meeting->id)->orderBy('position')->pluck('area_id')->all(),
            array_values($this->stored(EventMeeting::class)->where('event_id', $series->id)->orderBy('starts_at')->get()->all()),
        );

        $this->retire($admin['headers'], $shop, $target)->assertStatus(200);

        $this->assertSame([[$this->key($classroom), $this->key($shop)], [$this->key($classroom), $this->key($target)]], $rows(), 'The ended meeting keeps the retired area; the coming one names the area that takes it, the classroom kept.');
    }

    public function test_a_repeat_of_a_retire_moves_nothing(): void
    {
        $admin = $this->everything();
        $shop = $this->area($admin['headers']);
        $target = $this->area($admin['headers']);
        $other = $this->area($admin['headers']);
        $event = $this->event($shop, $this->now->addDays(3));

        $this->retire($admin['headers'], $shop, $target)->assertStatus(200);
        $entries = DB::table('audit_entries')->where('operation_id', 'retireArea')->count();
        $this->hooks->announced = [];
        $this->retire($admin['headers'], $shop, $other)->assertStatus(200);
        $this->assertSame($this->key($target), $this->firstAreaKey($event));
        $this->assertSame([$entries, []], [DB::table('audit_entries')->where('operation_id', 'retireArea')->count(), $this->announced(HookName::EventChanged)]);
    }

    /**
     * An admin who manages every area of the system, the global admin permission among them.
     *
     * @return array{personId: string, headers: array<string, string>}
     */
    private function everything(): array
    {
        $admin = $this->admin([Permission::SystemGlobalAdmin]);

        return ['personId' => $admin['personId'], 'headers' => $admin['headers']];
    }

    /**
     * An integration key given some permissions, made by an admin who holds them.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  list<string>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function keyWith(array $as, array $permissions): array
    {
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'permissions' => $permissions,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
        ], $as)->assertStatus(201);

        return $this->withKey((string) $made->json('key'));
    }

    /**
     * The public ids of the rows of an event's meetings that name an area.
     *
     * @param  Event  $event  The event.
     * @param  string  $areaId  The area.
     * @return list<string>
     */
    private function rowsNaming(Event $event, string $areaId): array
    {
        return array_values($this->stored(EventMeetingArea::class)->whereIn('event_meeting_id', $this->stored(EventMeeting::class)->where('event_id', $event->id)->pluck('id')->all())->where('area_id', $this->key($areaId))->pluck('public_id')->all());
    }

    /**
     * An event held in an area, made through the events part, published unless told otherwise.
     *
     * @param  string  $areaId  The area.
     * @param  CarbonImmutable  $start  Its first meeting's start.
     * @param  int  $meetings  How many meetings, a week apart.
     * @param  bool  $publish  Whether it is published.
     * @param  EventRegistration  $registration  How a person comes; free where they register here.
     */
    private function event(string $areaId, CarbonImmutable $start, int $meetings = 1, bool $publish = true, EventRegistration $registration = EventRegistration::None): Event
    {
        $events = $this->app->make(EventFixture::class);
        $details = $registration === EventRegistration::Here ? ['registration' => $registration, 'prices.member' => $events->money(0), 'prices.nonmember' => $events->money(0)] : ['registration' => $registration];

        return $events->event('Event '.$this->ids->next()->value, [$this->app->make(EventCategoryFixture::class)->category()], EventFixture::areaById($areaId), $start->toDateTimeImmutable(), $details, minutes: 120, meetings: $meetings, publish: $publish);
    }

    /**
     * Give an event's registrations the areas named, through the events part.
     *
     * @param  Event  $event  The event.
     * @param  array<string, ?int>  $areas  How long each area's door is kept unlocked, by its id; null for none.
     */
    private function setAccess(Event $event, array $areas): null
    {
        $this->assertInstanceOf(Event::class, $this->app->make(EventRepository::class)->setAccess($event, $this->access($areas)));

        return null;
    }

    /**
     * A course whose classes' registrations open the areas named.
     *
     * @param  array<string, ?int>  $areas  How long each area's door is kept unlocked, by its id; null for none.
     */
    private function courseOpening(array $areas): Course
    {
        $course = $this->app->make(CourseFixture::class)->forMembers();
        $changed = $this->app->make(Courses::class)->change($course, new CourseChange(null, null, null, false, null, false, null, null), $this->access($areas));
        $this->assertInstanceOf(Course::class, $changed);

        return $course;
    }

    /**
     * An access that opens some areas.
     *
     * @param  array<string, ?int>  $areas  How long each area's door is kept unlocked, by its id; null for none.
     */
    private function access(array $areas): EventAccess
    {
        $keys = [];
        $unlocks = [];
        foreach ($areas as $id => $seconds) {
            $keys[] = $this->key($id);
            if ($seconds !== null) {
                $unlocks[$this->key($id)] = $seconds;
            }
        }

        return new EventAccess($keys, [], 900, 900, true, $unlocks);
    }

    /**
     * Set an area's age lines through the operation.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  string  $areaId  The area.
     * @param  array<int, string>  $lines  Each band's line by the age it starts at.
     */
    private function setLines(array $as, string $areaId, array $lines): void
    {
        $body = ['ageLines' => array_map(static fn (int $from, string $line): array => ['fromAge' => $from, 'line' => $line], array_keys($lines), array_values($lines))];
        $this->callOperation('PUT', '/api/v1/areas/'.$areaId.'/ageLines', $body, $this->withTagOf('/api/v1/areas/'.$areaId, $as))->assertStatus(200);
    }

    /**
     * Retire an area through the operation.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $areaId  The area.
     * @param  ?string  $moveTo  The area that takes what uses it; null for none.
     * @param  string  $more  More of the query, from its ampersand.
     * @return TestResponse<Response>
     */
    private function retire(array $as, string $areaId, ?string $moveTo = null, string $more = ''): TestResponse
    {
        return $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$areaId.($moveTo === null ? '' : '?moveTo='.$moveTo.$more), headers: $as);
    }

    /**
     * An area's row key, by its id.
     *
     * @param  string  $areaId  The area's id.
     */
    private function key(string $areaId): int
    {
        return $this->stored(AreaRecord::class)->where('public_id', $areaId)->firstOrFail()->id;
    }

    /**
     * An area's name, by its id.
     *
     * @param  string  $areaId  The area's id.
     */
    private function nameOf(string $areaId): string
    {
        return $this->stored(AreaRecord::class)->where('public_id', $areaId)->firstOrFail()->name;
    }

    /**
     * An event as it is stored now.
     *
     * @param  Event  $event  The event.
     */
    private function fresh(Event $event): Event
    {
        return $this->stored(Event::class)->whereKey($event->id)->firstOrFail();
    }

    /**
     * The areas an event's registrations open, with how long each is kept unlocked.
     *
     * @param  Event  $event  The event.
     * @return array<int, ?int> By the area's row key.
     */
    private function eventUnlocks(Event $event): array
    {
        /** @var array<int, ?int> */
        return $this->stored(EventAccessArea::class)->where('event_id', $event->id)->orderBy('area_id')->pluck('unlock_seconds', 'area_id')->all();
    }

    /**
     * The areas a course's classes' registrations open, with how long each is kept unlocked.
     *
     * @param  Course  $course  The course.
     * @return array<int, ?int> By the area's row key.
     */
    private function courseUnlocks(Course $course): array
    {
        /** @var array<int, ?int> */
        return $this->stored(CourseAccessArea::class)->where('course_id', $course->id)->orderBy('area_id')->pluck('unlock_seconds', 'area_id')->all();
    }

    /**
     * The area a certification is managed from, by its row key.
     *
     * @param  string  $certificationId  The certification's id.
     */
    private function certificationArea(string $certificationId): ?int
    {
        return $this->stored(Certification::class)->where('public_id', $certificationId)->firstOrFail()->area_id;
    }

    /**
     * An area's own lines, by the age each band starts at.
     *
     * @param  string  $areaId  The area's id.
     * @return array<int, string>
     */
    private function linesOf(string $areaId): array
    {
        $lines = [];
        foreach ($this->stored(AreaAgeLine::class)->where('area_id', $this->key($areaId))->orderBy('from_age')->get()->all() as $row) {
            $lines[$row->from_age] = $row->line->value;
        }

        return $lines;
    }

    /**
     * A moment as the API writes it.
     *
     * @param  CarbonImmutable  $moment  The moment.
     */
    private static function iso(CarbonImmutable $moment): string
    {
        return $moment->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
