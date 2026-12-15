<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\SessionRegistration;
use App\Http\Requests\Places\SetAgeLinesRequest;
use App\Models\Areas\Area as AreaRecord;
use App\Models\Areas\AreaAgeLine;
use App\Models\Certifications\Certification;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramAccessArea;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionAccessArea;
use App\Models\Sessions\SessionArea;
use App\Services\Programs\Programs;
use App\Services\Sessions\SessionRepository;
use App\Support\Programs\ProgramChange;
use App\Support\Sessions\SessionAccess;
use Carbon\CarbonImmutable;
use Database\Fixtures\CategoryFixture;
use Database\Fixtures\ProgramFixture;
use Database\Fixtures\RegistrationFixture;
use Database\Fixtures\SessionFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Certifications\CertificationsTestCase;

/**
 * Retiring an area moves what uses it besides what is inside it (docs/design.md ACC-29, EVT-25, EVT-34,
 * EVT-39, CERT-1, AGE-4), the clock stopped: every coming session held in it is held in the area that takes
 * it, its times kept, one under way included, a published one announced with its reason; every
 * coming session and every program whose access opens it opens that area once, the retired area's door kept
 * unlocked turned off and nothing of it carried to the taker's doors; every
 * certification managed from it is managed from there; and that area takes, band by band, the stricter
 * age line. All of it moves in one act with the areas, tools and hardware, each audited as the retiring's,
 * and a past session, a canceled one, a retired program and a retired certification stay where they were.
 * Without an area to take them, each of these is still a use, and age lines alone are not. A double
 * booking at the area that takes a session moves nothing until it is allowed. Each type asks what its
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
        $underWay = $this->event($shop, $this->now->addDays(4), 2880);
        $draft = $this->event($shop, $this->now->addDays(10), publish: false);
        $past = $this->event($shop, $this->now->addDays(2));
        $canceled = $this->event($shop, $this->now->addDays(12));
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($canceled, 'Called off.'));
        $opening = $this->event($elsewhere, $this->now->addDays(14));
        $this->setAccess($opening, [$shop => 600, $target => 300, $elsewhere => null]);
        $openingShopOnly = $this->event($elsewhere, $this->now->addDays(15));
        $this->setAccess($openingShopOnly, [$shop => null, $elsewhere => 600]);
        $unlocking = $this->event($elsewhere, $this->now->addDays(16));
        $this->setAccess($unlocking, [$shop => 1800]);
        $program = $this->programOpening([$shop => null, $target => 900]);
        $unlockingProgram = $this->programOpening([$shop => 1800]);
        $retiredProgram = $this->programOpening([$shop => null]);
        $this->app->make(Programs::class)->retire($retiredProgram);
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
        $this->assertSame([$this->key($target), $this->key($target)], [$this->firstAreaKey($underWay), $this->firstAreaKey($draft)], 'An event under way and a draft are held there.');
        $this->assertSame([$this->key($shop), $this->key($shop)], [$this->firstAreaKey($past), $this->firstAreaKey($canceled)], 'A past and a canceled event keep where they were.');
        $this->assertSame([$underWay->starts_at->getTimestamp(), $underWay->ends_at->getTimestamp()], [$this->fresh($underWay)->starts_at->getTimestamp(), $this->fresh($underWay)->ends_at->getTimestamp()], 'Its times are kept.');
        $this->assertSame('Held in '.$this->nameOf($target).' now: '.$this->nameOf($shop).' was retired.', $this->fresh($underWay)->move_reason);
        $this->assertSame([['sessionId' => $underWay->public_id]], array_map(static fn (array $details): array => ['sessionId' => $details['sessionId'] ?? null], $this->announced(HookName::SessionChanged)), 'The published event alone is announced.');
        $this->assertEqualsCanonicalizing([$this->key($target) => 300, $this->key($elsewhere) => null], $this->sessionUnlocks($opening), 'Once, the taker keeping its own time and the retired area\'s turned off.');
        $this->assertEqualsCanonicalizing([$this->key($target) => null, $this->key($elsewhere) => 600], $this->sessionUnlocks($openingShopOnly), 'An access with no unlock at the retired area keeps the rest as it was.');
        $this->assertSame([$this->key($target) => null], $this->sessionUnlocks($unlocking), 'The door kept unlocked is turned off on the move.');
        $this->assertSame([$this->key($target) => 900], $this->programUnlocks($program));
        $this->assertSame([$this->key($target) => null], $this->programUnlocks($unlockingProgram), 'So is a program\'s.');
        $this->assertSame([$this->key($shop) => null], $this->programUnlocks($retiredProgram), 'A retired program stays.');
        $this->assertSame([$this->key($target), $this->key($shop)], [$this->certificationArea($certification), $this->certificationArea($retiredCertification)]);
        $this->assertSame([0 => 'notAtAll', 16 => 'notAtAll', 18 => 'notAtAll'], $this->linesOf($target), 'Band by band, the stricter.');
        $movedRows = [
            'the event under way' => $this->rowsNaming($underWay, $target),
            'the draft' => $this->rowsNaming($draft, $target),
            'the certification' => [$certification],
            'the tool' => [$tool],
            'the event\'s access' => $this->stored(SessionAccessArea::class)->where('session_id', $openingShopOnly->id)->where('area_id', $this->key($target))->pluck('public_id')->all(),
            'the program\'s access' => $this->stored(ProgramAccessArea::class)->where('program_id', $unlockingProgram->id)->pluck('public_id')->all(),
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
            'a coming event held in it' => fn (string $area): Session => $this->event($area, $this->now->addDays(3)),
            'a coming event whose access opens it' => fn (string $area): null => $this->setAccess($this->event($other, $this->now->addDays(3)), [$area => null]),
            'a program whose access opens it' => fn (string $area): Program => $this->programOpening([$area => null]),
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
            'events.session.edit' => [fn (string $area): Session => $this->event($area, $this->now->addDays(3)), $access],
            'events.program.edit' => [fn (string $area): Program => $this->programOpening([$area => null]), $access],
            'certifications.certification.edit' => [fn (string $area): string => $this->certification($admin['headers'], ['areaId' => $area]), $access],
        ];
        $other = $this->area($admin['headers']);
        $cases['events.session.edit, for the access'] = [fn (string $area): null => $this->setAccess($this->event($other, $this->now->addDays(3)), [$area => null]), $access];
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
        $this->retire($this->keyWith($admin['headers'], [...$access, 'events.session.cancel', 'events.session.create', 'events.session.edit', 'events.session.publish', 'events.session.repeat', 'events.sessionArea.view', 'events.sessionChangeRequestList.view', 'events.sessionPublisher.edit']), $area, $target)->assertStatus(200);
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
        $later = $this->event($shop, $this->now->addDays(9), registration: SessionRegistration::Here);
        $sooner = $this->event($shop, $this->now->addDays(2), registration: SessionRegistration::Here);
        $people = $this->people;
        $registrant = $people->person();
        $this->app->make(RegistrationFixture::class)->byAdmin($sooner, $registrant, $people->person());
        $this->app->make(RegistrationFixture::class)->byAdmin($sooner, $people->person(), $people->person());
        $this->app->make(RegistrationFixture::class)->byAdmin($later, $registrant, $people->person());
        $draft = $this->event($shop, $this->now->addDays(4), publish: false);
        $opening = $this->event($other, $this->now->addDays(3));
        $this->setAccess($opening, [$shop => 900]);
        $plainOpening = $this->event($other, $this->now->addDays(5));
        $this->setAccess($plainOpening, [$shop => null]);
        $program = $this->programOpening([$shop => 600]);
        $certification = $this->certification($admin['headers'], ['areaId' => $shop]);
        $this->setLines($admin['headers'], $shop, [18 => 'notAtAll']);

        $preview = $this->callOperation('GET', '/api/v1/areas/'.$shop.'/retirementPreview', headers: $admin['headers'])->assertStatus(200);
        $this->assertRespondsAsDeclared($preview);
        $this->assertTrue($preview->json('moveToNeeded'));
        $this->assertSame([1, [$room]], [$preview->json('areas.total'), array_column((array) $preview->json('areas.items'), 'id')]);
        $this->assertSame([[$tool], [$reader['id']]], [array_column((array) $preview->json('tools.items'), 'id'), array_column((array) $preview->json('hardware.items'), 'id')]);
        $this->assertSame([3, [$sooner->public_id, $draft->public_id, $later->public_id]], [$preview->json('comingSessions.total'), array_column((array) $preview->json('comingSessions.items'), 'id')], 'By their start.');
        $this->assertSame(self::iso($this->now->addDays(2)), $preview->json('comingSessions.items.0.startsAt'));
        $this->assertEqualsCanonicalizing([$opening->public_id, $plainOpening->public_id], array_column((array) $preview->json('sessionAccess.items'), 'id'));
        $this->assertSame([[$program->public_id], [$certification]], [array_column((array) $preview->json('programAccess.items'), 'id'), array_column((array) $preview->json('certifications.items'), 'id')]);
        $this->assertSame([1, [$opening->public_id], 1, [$program->public_id]], [$preview->json('sessionUnlocksTurnedOff.total'), array_column((array) $preview->json('sessionUnlocksTurnedOff.items'), 'id'), $preview->json('programUnlocksTurnedOff.total'), array_column((array) $preview->json('programUnlocksTurnedOff.items'), 'id')], 'Each door kept unlocked that the move turns off, and not an access with none.');
        $this->assertSame([2, 2], [$preview->json('notifiedSessions'), $preview->json('notifiedPeople')], 'The published events moved, and the people registered for them, each once; not the draft.');
        $this->assertSame([['fromAge' => 18, 'line' => 'notAtAll']], self::withoutTags($preview->json('ageLines')));

        $viewer = $this->admin(self::everyPermissionOf([Area::Access]));
        $seen = $this->callOperation('GET', '/api/v1/areas/'.$shop.'/retirementPreview', headers: $viewer['headers'])->assertStatus(200);
        $this->assertSame([3, [$sooner->public_id, $later->public_id]], [$seen->json('comingSessions.total'), array_column((array) $seen->json('comingSessions.items'), 'id')], 'A draft is counted, not named, to one who does not read every event.');
        $this->assertSame([1, [$program->public_id], 1, [], 1, [$program->public_id]], [$seen->json('programAccess.total'), array_column((array) $seen->json('programAccess.items'), 'id'), $seen->json('certifications.total'), $seen->json('certifications.items'), $seen->json('programUnlocksTurnedOff.total'), array_column((array) $seen->json('programUnlocksTurnedOff.items'), 'id')], 'A program not retired is named to anyone, as reading one answers it; a certification is counted, not named.');
        $this->assertNull($this->callOperation('GET', '/api/v1/areas/'.$shop, headers: $admin['headers'])->json('retiredAt'), 'Nothing is written.');

        $empty = $this->area($admin['headers']);
        $this->assertFalse($this->callOperation('GET', '/api/v1/areas/'.$empty.'/retirementPreview', headers: $admin['headers'])->json('moveToNeeded'));
        $this->retire($admin['headers'], $shop, $other)->assertStatus(200);
        $gone = $this->callOperation('GET', '/api/v1/areas/'.$shop.'/retirementPreview', headers: $admin['headers'])->assertStatus(200);
        $this->assertSame([false, 0, [], 0, []], [$gone->json('moveToNeeded'), $gone->json('comingSessions.total'), $gone->json('comingSessions.items'), $gone->json('certifications.total'), $gone->json('ageLines')], 'A retired area moves nothing.');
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
                $this->programOpening([$shop => null]);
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

    public function test_a_retired_area_on_one_row_of_several_moves_that_row_alone(): void
    {
        $admin = $this->everything();
        $shop = $this->area($admin['headers']);
        $classroom = $this->area($admin['headers']);
        $target = $this->area($admin['headers']);
        $sessions = $this->app->make(SessionFixture::class);
        $session = $sessions->event('Session '.$this->ids->next()->value, [$this->app->make(CategoryFixture::class)->category()], SessionFixture::areaById($classroom, $shop), $this->now->addDays(2)->toDateTimeImmutable(), ['registration' => SessionRegistration::None], minutes: 120);

        $this->retire($admin['headers'], $shop, $target)->assertStatus(200);

        $this->assertSame([$this->key($classroom), $this->key($target)], $this->stored(SessionArea::class)->where('session_id', $session->id)->orderBy('position')->pluck('area_id')->all(), 'The row of the retired area names the area that takes it, the classroom kept.');
    }

    public function test_a_repeat_of_a_retire_moves_nothing(): void
    {
        $admin = $this->everything();
        $shop = $this->area($admin['headers']);
        $target = $this->area($admin['headers']);
        $other = $this->area($admin['headers']);
        $session = $this->event($shop, $this->now->addDays(3));

        $this->retire($admin['headers'], $shop, $target)->assertStatus(200);
        $entries = DB::table('audit_entries')->where('operation_id', 'retireArea')->count();
        $this->hooks->announced = [];
        $this->retire($admin['headers'], $shop, $other)->assertStatus(200);
        $this->assertSame($this->key($target), $this->firstAreaKey($session));
        $this->assertSame([$entries, []], [DB::table('audit_entries')->where('operation_id', 'retireArea')->count(), $this->announced(HookName::SessionChanged)]);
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
     * The public ids of the rows of a session's areas that name an area.
     *
     * @param  Session  $session  The session.
     * @param  string  $areaId  The area.
     * @return list<string>
     */
    private function rowsNaming(Session $session, string $areaId): array
    {
        return array_values($this->stored(SessionArea::class)->where('session_id', $session->id)->where('area_id', $this->key($areaId))->pluck('public_id')->all());
    }

    /**
     * A session held in an area, made through the events part, published unless told otherwise.
     *
     * @param  string  $areaId  The area.
     * @param  CarbonImmutable  $start  Its start.
     * @param  int  $minutes  How long it lasts.
     * @param  bool  $publish  Whether it is published.
     * @param  SessionRegistration  $registration  How a person comes; free where they register here.
     */
    private function event(string $areaId, CarbonImmutable $start, int $minutes = 120, bool $publish = true, SessionRegistration $registration = SessionRegistration::None): Session
    {
        $sessions = $this->app->make(SessionFixture::class);
        $details = $registration === SessionRegistration::Here ? ['registration' => $registration, 'prices.member' => $sessions->money(0), 'prices.nonmember' => $sessions->money(0)] : ['registration' => $registration];

        return $sessions->event('Session '.$this->ids->next()->value, [$this->app->make(CategoryFixture::class)->category()], SessionFixture::areaById($areaId), $start->toDateTimeImmutable(), $details, minutes: $minutes, publish: $publish);
    }

    /**
     * Give a session's registrations the areas named, through the events part.
     *
     * @param  Session  $session  The session.
     * @param  array<string, ?int>  $areas  How long each area's door is kept unlocked, by its id; null for none.
     */
    private function setAccess(Session $session, array $areas): null
    {
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->setAccess($session, $this->access($areas)));

        return null;
    }

    /**
     * A program whose classes' registrations open the areas named.
     *
     * @param  array<string, ?int>  $areas  How long each area's door is kept unlocked, by its id; null for none.
     */
    private function programOpening(array $areas): Program
    {
        $program = $this->app->make(ProgramFixture::class)->forMembers();
        $changed = $this->app->make(Programs::class)->change($program, new ProgramChange(null, null, null, false, null, false, null, null), $this->access($areas));
        $this->assertInstanceOf(Program::class, $changed);

        return $program;
    }

    /**
     * An access that opens some areas.
     *
     * @param  array<string, ?int>  $areas  How long each area's door is kept unlocked, by its id; null for none.
     */
    private function access(array $areas): SessionAccess
    {
        $keys = [];
        $unlocks = [];
        foreach ($areas as $id => $seconds) {
            $keys[] = $this->key($id);
            if ($seconds !== null) {
                $unlocks[$this->key($id)] = $seconds;
            }
        }

        return new SessionAccess($keys, [], 900, 900, true, $unlocks);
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
     * A session as it is stored now.
     *
     * @param  Session  $session  The session.
     */
    private function fresh(Session $session): Session
    {
        return $this->stored(Session::class)->whereKey($session->id)->firstOrFail();
    }

    /**
     * The areas a session's registrations open, with how long each is kept unlocked.
     *
     * @param  Session  $session  The session.
     * @return array<int, ?int> By the area's row key.
     */
    private function sessionUnlocks(Session $session): array
    {
        /** @var array<int, ?int> */
        return $this->stored(SessionAccessArea::class)->where('session_id', $session->id)->orderBy('area_id')->pluck('unlock_seconds', 'area_id')->all();
    }

    /**
     * The areas a program's classes' registrations open, with how long each is kept unlocked.
     *
     * @param  Program  $program  The program.
     * @return array<int, ?int> By the area's row key.
     */
    private function programUnlocks(Program $program): array
    {
        /** @var array<int, ?int> */
        return $this->stored(ProgramAccessArea::class)->where('program_id', $program->id)->orderBy('area_id')->pluck('unlock_seconds', 'area_id')->all();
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
