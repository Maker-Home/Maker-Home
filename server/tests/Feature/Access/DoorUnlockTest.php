<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Access\AccessAction;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Access\AccessRecord;
use App\Models\Areas\Area as Place;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Sessions\Session;
use App\Models\Tools\Tool;
use App\Services\Access\AccessRecordPresence;
use App\Services\Audit\MigrationWindow;
use App\Services\Sessions\SessionRepository;
use App\Services\Settings\StoredSettings;
use App\Support\Access\AccessSettings;
use App\Support\Refusal;
use App\Support\Sessions\BookedAreaInput;
use App\Support\Sessions\SessionAccess;
use App\Support\Sessions\SessionPlaceInput;
use App\Support\Sessions\SessionSchedule;
use Carbon\CarbonImmutable;
use Database\Fixtures\CategoryFixture;
use Database\Fixtures\PersonFixture;
use Database\Fixtures\SessionFixture;
use Database\Fixtures\SettingFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Feature\Areas\AreasTestCase;
use Tests\Support\Api\RecordWrites;
use Tests\Support\Hardware\DeviceKeys;

/**
 * A door kept unlocked by itself for a session, end to end: the reader at the door learns until when from the read
 * of its own state, which writes nothing, asks by the access check's unlock, and the first ask in a span writes the
 * access record's one entry (EVT-39, ACC-1, ACC-12, ACC-13, HW-7, HW-9).
 *
 * Every moment is a minute from now, the clock stopped, and the limit lowered is put back. A lock held from
 * another connection, and the trigger one test puts on the access record, are let go of whatever the outcome.
 */
final class DoorUnlockTest extends AreasTestCase
{
    /**
     * The name of the trigger, its function and its sequence that one test puts on the access record: its own,
     * so that a run removes what a broken run left before it makes them.
     */
    private const string UNLOCK_TRIGGER = 'door_unlock_run_again_test';

    /** @var list<string> The statements the test has seen, as they were sent, each followed by its values. */
    private array $statements = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::now()->utc()->startOfMinute());
        DB::listen(function (QueryExecuted $query): void {
            $this->statements[] = $query->sql.' '.json_encode($query->bindings, JSON_THROW_ON_ERROR);
        });
    }

    public function test_a_reader_at_the_door_learns_until_when_and_the_first_ask_of_a_span_writes_its_one_entry(): void
    {
        $as = $this->manager()['headers'];
        $door = $this->area($as);
        $reader = $this->readerAt($as, 'area', $door);
        $display = $this->wallDisplayAt($as, $door);
        $opens = CarbonImmutable::now()->addHours(3);
        $session = $this->sessionAt($door, $opens, 3600);
        $key = $this->keyOf($reader['id']);

        $this->travelTo($opens->subSecond());
        $this->assertNull($this->untilAt($reader), 'A second before the window opens it is locked.');
        $this->assertSame(0, $this->unlockEntries($key));

        $this->travelTo($opens);
        $this->assertMoment($opens->addHour(), $this->readUntil($reader));
        $this->assertSame(0, $this->unlockEntries($key), 'The read of its own state writes nothing.');
        $this->assertMoment($opens->addHour(), $this->untilAt($reader));
        $entries = $this->stored(AccessRecord::class)->where('integration_key_id', $key->id)->where('action', AccessAction::Unlock->value)->get()->all();
        $this->assertCount(1, $entries);
        $entry = $entries[0];
        $this->assertSame(
            [true, null, null, null, null, $this->areaKey($door), null, $session->id],
            [$entry->allowed, $entry->reason, $entry->person_id, $entry->credential_type, $entry->tool_id, $entry->area_id, $entry->session_pass_id, $entry->session_id],
        );
        $this->assertTrue($entry->checked_at->equalTo($opens), 'Checked at the moment of the ask.');
        $this->assertTrue($entry->unlocked_until?->equalTo($opens->addHour()), 'Until the end of the span.');

        $this->travelTo($opens->addHour()->subSecond());
        $this->assertMoment($opens->addHour(), $this->untilAt($reader));
        $this->assertSame(1, $this->unlockEntries($key), 'A later ask in the span writes none.');

        $this->setUnlock($session, $door, 5400);
        $this->assertMoment($opens->addMinutes(90), $this->untilAt($reader));
        $this->assertSame(2, $this->unlockEntries($key), 'A span grown has a new end, and so one more entry.');

        $this->assertNull($this->readUntil($display), 'A wall display, which may not make the access check, is told nothing.');
        $this->askUnlock($display['key'])->assertStatus(403);
        $this->assertSame(0, $this->unlockEntries($this->keyOf($display['id'])), 'A wall display writes nothing.');

        $this->assertMoment($opens->addMinutes(90), $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $this->manager()['headers'])->assertStatus(200)->json('unlockedUntil'), 'The read of the hardware, by an admin signed in now.');
        $this->travelTo($opens->addMinutes(90));
        $this->assertNull($this->untilAt($reader), 'At its end it is locked.');
        $this->assertSame(2, $this->unlockEntries($key));
    }

    public function test_the_list_of_hardware_answers_it_at_the_same_cost_however_many_pieces(): void
    {
        $as = $this->manager()['headers'];
        $door = $this->area($as);
        $steward = $this->steward($door)['headers'];
        $first = $this->readerAt($as, 'area', $door);
        $opens = CarbonImmutable::now()->subMinutes(10);
        $this->sessionAt($door, $opens, 3600);

        $this->listed($steward);
        $one = $this->listed($steward);
        $this->assertMoment($opens->addHour(), $this->itemOf($one['items'], $first['id'])['unlockedUntil']);
        $inside = $this->area($as, $door);
        $this->readerAt($as, 'area', $inside);
        $this->readerAt($as, 'area', $door);
        $this->listed($steward);
        $three = $this->listed($steward);

        $this->assertCount(1, $one['items']);
        $this->assertCount(3, $three['items']);
        $this->assertSame($one['unlockReads'], $three['unlockReads'], 'The spans of a page of three are read in the statements of one.');
        $this->assertSame($one['statements'], $three['statements'], 'Three pieces cost what one does.');
        $this->assertSame(1, count(array_filter($three['items'], static fn (array $item): bool => $item['unlockedUntil'] === null)), 'Inside the door nothing is unlocked.');
    }

    public function test_a_mark_on_the_door_or_above_keeps_it_locked(): void
    {
        $as = $this->manager()['headers'];
        [$building, $door] = $this->chain($as, 2);
        $reader = $this->readerAt($as, 'area', $door);
        $this->sessionAt($door, CarbonImmutable::now()->subMinutes(10), 3600);
        $this->assertNotNull($this->untilAt($reader));

        foreach ([$door, $building] as $marked) {
            $this->callOperationFromRead('POST', '/api/v1/areas/'.$marked.'/takeOutOfService', ['reason' => 'Sample repair'], $as)->assertStatus(200);
            $this->assertNull($this->untilAt($reader), 'A mark keeps it locked.');
            $this->callOperationFromRead('POST', '/api/v1/areas/'.$marked.'/returnToService', headers: $as)->assertStatus(200);
        }
        $this->assertNotNull($this->untilAt($reader));
        $this->assertSame(1, $this->unlockEntries($this->keyOf($reader['id'])), 'Only the read that found it unlocked wrote.');
    }

    public function test_only_an_event_published_or_private_and_not_canceled_unlocks_and_a_moved_one_is_read_at_its_new_time(): void
    {
        $as = $this->manager()['headers'];
        $door = $this->area($as);
        $reader = $this->readerAt($as, 'area', $door);
        $opens = CarbonImmutable::now()->subMinutes(10);
        $draft = $this->sessionAt($door, $opens, 3600, publish: false);
        $this->assertNull($this->untilAt($reader), 'A draft unlocks nothing.');
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SessionFixture::class)->publish($draft));
        $this->assertMoment($opens->addHour(), $this->untilAt($reader), 'The same event published unlocks.');

        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SessionRepository::class)->cancel($draft, 'Called off'));
        $this->assertNull($this->untilAt($reader), 'A canceled event unlocks nothing.');

        $private = $this->sessionAt($door, $opens, 1800, private: true);
        $this->assertMoment($opens->addMinutes(30), $this->untilAt($reader), 'A private event unlocks.');

        $moved = $opens->addDays(2);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SessionRepository::class)->schedule($private, new SessionSchedule($moved->addMinutes(15)->toDateTimeImmutable(), $moved->addHours(2)->toDateTimeImmutable(), null, null, 'Moved', byMove: true)));
        $this->assertNull($this->untilAt($reader), 'The old time no longer holds.');
        $this->travelTo($moved);
        $this->assertMoment($moved->addMinutes(30), $this->untilAt($reader), 'The new time does.');
    }

    public function test_a_lowered_limit_cuts_the_time_and_a_time_switched_off_locks(): void
    {
        $as = $this->manager()['headers'];
        $door = $this->area($as);
        $reader = $this->readerAt($as, 'area', $door);
        $opens = CarbonImmutable::now()->subMinutes(10);
        $session = $this->sessionAt($door, $opens, 7200);

        try {
            $this->limit(3600);
            $this->assertMoment($opens->addHour(), $this->untilAt($reader), 'Cut at the limit as it stands now.');
        } finally {
            $this->limit(AccessSettings::DEFAULT_DOOR_UNLOCK_MAX_SECONDS);
        }
        $this->assertMoment($opens->addHours(2), $this->untilAt($reader));

        $set = $this->app->make(SessionRepository::class)->setAccess($session, new SessionAccess([$this->areaKey($door)], [], 900, 900, false));
        $this->assertInstanceOf(Session::class, $set);
        $this->assertNull($this->untilAt($reader), 'A time switched off locks.');
    }

    public function test_a_reader_at_a_tool_another_area_an_area_inside_or_nowhere_is_never_unlocked(): void
    {
        $as = $this->manager()['headers'];
        $door = $this->area($as);
        $inside = $this->area($as, $door);
        $atTool = $this->readerAt($as, 'tool', $this->tool($as, $door));
        $atInside = $this->readerAt($as, 'area', $inside);
        $atOther = $this->readerAt($as, 'area', $this->area($as));
        $nowhere = $this->reader($as);
        $this->sessionAt($door, CarbonImmutable::now()->subMinutes(10), 3600);

        foreach (['at a tool in the door' => $atTool, 'inside the door' => $atInside, 'at another area' => $atOther, 'nowhere' => $nowhere] as $where => $reader) {
            $this->assertNull($this->untilAt($reader), $where);
            $this->assertSame(0, $this->unlockEntries($this->keyOf($reader['id'])), $where);
        }
    }

    public function test_an_unlock_sends_nothing_else(): void
    {
        $as = $this->manager()['headers'];
        $door = $this->area($as);
        $reader = $this->readerAt($as, 'area', $door);
        $this->sessionAt($door, CarbonImmutable::now()->subMinutes(10), 3600);

        foreach ([['credential' => 'sample-scanned-code'], ['areaId' => $door], ['personId' => 'AAAAAAAA']] as $more) {
            $this->callOperation('POST', '/api/v1/access/check', ['action' => 'unlock', ...$more], $this->withKey($reader['key']))
                ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields.action', fn (mixed $words): bool => is_string($words) && $words !== '');
        }
        $this->callOperation('POST', '/api/v1/access/check', ['action' => 'start'], $this->withKey($reader['key']))->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields.credential', fn (mixed $words): bool => is_string($words) && $words !== '');
        $this->assertSame(0, $this->unlockEntries($this->keyOf($reader['id'])));
    }

    public function test_any_caller_but_a_reader_with_a_latch_at_a_place_is_answered_locked_and_writes_nothing(): void
    {
        $as = $this->manager()['headers'];
        $door = $this->area($as);
        $this->sessionAt($door, CarbonImmutable::now()->subMinutes(10), 3600);
        $cameraId = (string) $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Camera '.$this->ids->next()->value, 'type' => 'cameraBarcodeReader'], $as)->assertStatus(201)->json('id');
        $camera = ['id' => $cameraId, 'key' => $this->keyFor($cameraId)];
        $this->locate($as, $cameraId, 'area', $door)->assertStatus(200);
        $nowhere = $this->reader($as);
        $before = $this->stored(AccessRecord::class)->where('action', AccessAction::Unlock->value)->count();

        foreach (['A camera, which holds no latch' => $this->withKey($camera['key']), 'A reader located nowhere' => $this->withKey($nowhere['key']), 'An admin signed in' => $as] as $who => $headers) {
            $asked = $this->callOperation('POST', '/api/v1/access/check', ['action' => 'unlock'], $headers)->assertStatus(200);
            $this->assertRespondsAsDeclared($asked);
            $this->assertSame([false, '', null], [$asked->json('allowed'), $asked->json('reason'), $asked->json('unlockedUntil')], $who);
        }
        $this->assertSame($before, $this->stored(AccessRecord::class)->where('action', AccessAction::Unlock->value)->count(), 'Nothing is written for a locked answer.');
    }

    public function test_the_read_of_its_own_state_writes_no_record_and_the_ask_writes_the_entry(): void
    {
        $as = $this->manager()['headers'];
        $door = $this->area($as);
        $reader = $this->readerAt($as, 'area', $door);
        $this->sessionAt($door, CarbonImmutable::now()->subMinutes(10), 3600);
        $writes = new RecordWrites;

        $this->assertSame([], $writes->of(fn (): mixed => $this->current($reader['key'])->assertStatus(200)), 'A GET writes no record table.');
        $this->assertContains('access_records', $writes->of(fn (): mixed => $this->askUnlock($reader['key'])->assertStatus(200)));
        $this->assertSame([], $writes->of(fn (): mixed => $this->askUnlock($reader['key'])->assertStatus(200)), 'The same ask sent twice writes the entry once.');
    }

    public function test_both_lists_answer_the_entry_and_its_event_only_to_a_caller_who_may_read_it(): void
    {
        $manager = $this->manager()['headers'];
        $events = $this->admin([...self::everyPermissionOf([Area::Access, Area::Events]), Permission::MembersPersonView])['headers'];
        $door = $this->area($manager);
        $reader = $this->readerAt($manager, 'area', $door);
        $opens = CarbonImmutable::now()->subMinutes(10);
        $private = $this->sessionAt($door, $opens, 3600, private: true);
        $this->untilAt($reader);
        $entry = $this->stored(AccessRecord::class)->where('integration_key_id', $this->keyOf($reader['id'])->id)->where('action', AccessAction::Unlock->value)->sole();

        $listed = $this->callOperation('GET', '/api/v1/accessRecords?hardwareId='.$reader['id'].'&action=unlock', headers: $events)->assertStatus(200);
        $this->assertRespondsAsDeclared($listed);
        $this->assertSame([$entry->public_id], array_column($listed->json('items'), 'id'));
        $this->assertSame(['unlock', true, null, null, ['id' => $private->public_id, 'name' => 'Door night']], [$listed->json('items.0.action'), $listed->json('items.0.allowed'), $listed->json('items.0.person'), $listed->json('items.0.credentialType'), ApiTestCase::withoutTags($listed->json('items.0.session'))]);
        $this->assertMoment($opens->addHour(), $listed->json('items.0.unlockedUntil'));
        $this->assertSame([$entry->public_id], array_column($this->callOperation('GET', '/api/v1/accessRecords?hardwareId='.$reader['id'].'&allowed=true', headers: $events)->assertStatus(200)->json('items'), 'id'), 'A filter by result treats it as allowed.');
        $this->assertSame([], $this->callOperation('GET', '/api/v1/accessRecords?hardwareId='.$reader['id'].'&action=start', headers: $events)->assertStatus(200)->json('items'));

        $withheld = $this->callOperation('GET', '/api/v1/accessRecords?hardwareId='.$reader['id'], headers: $manager)->assertStatus(200);
        $this->assertSame([$entry->public_id, null], [$withheld->json('items.0.id'), $withheld->json('items.0.session')], 'A private event is given only to a caller who reads every event.');
        $this->assertMoment($opens->addHour(), $withheld->json('items.0.unlockedUntil'));

        $ofSession = $this->callOperation('GET', '/api/v1/sessions/'.$private->public_id.'/accessRecords', headers: $events)->assertStatus(200);
        $this->assertRespondsAsDeclared($ofSession);
        $this->assertSame([$entry->public_id], array_column($ofSession->json('items'), 'id'), 'The event lists its unlock entry, which names no person.');
        $this->assertSame([$entry->public_id], array_column($this->callOperation('GET', '/api/v1/sessions/'.$private->public_id.'/accessRecords?allowed=true', headers: $events)->assertStatus(200)->json('items'), 'id'));
    }

    public function test_an_unlock_entry_is_no_visit_and_no_report_of_checks_counts_it(): void
    {
        $as = $this->admin(self::everyPermissionOf([Area::Access, Area::Reports]))['headers'];
        $door = $this->area($as);
        $reader = $this->readerAt($as, 'area', $door);
        $this->sessionAt($door, CarbonImmutable::now()->subMinutes(10), 3600);
        $this->untilAt($reader);
        $this->assertSame(1, $this->unlockEntries($this->keyOf($reader['id'])));
        $place = $this->stored(Place::class)->where('public_id', $door)->firstOrFail();
        $today = CarbonImmutable::now()->format('Y-m-d');

        $this->assertSame([], $this->app->make(AccessRecordPresence::class)->listEveryonePresent($place, 3600, CarbonImmutable::now()->toDateTimeImmutable()), 'Nobody is in the building by it.');
        foreach (['accessEntriesByHour' => ['from' => $today, 'to' => $today, 'parameters' => ['areaId' => $door]], 'accessRefusals' => ['from' => $today, 'to' => $today, 'parameters' => ['areaId' => $door]], 'accessRecordList' => ['parameters' => ['areaId' => $door]]] as $report => $body) {
            $run = $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', $body, $as)->assertStatus(202);
            $this->assertSame('done', $run->json('state'), $report);
            $this->assertSame([], $run->json('result.rows'), $report.' counts no unlock entry.');
        }
        $this->callOperation('POST', '/api/v1/reports/accessRecordList/runs', ['parameters' => ['areaId' => $door, 'action' => 'unlock']], $as)->assertStatus(400);
        $cardUse = $this->callOperation('POST', '/api/v1/reports/accessCardUse/runs', ['from' => $today, 'to' => $today], $as)->assertStatus(202);
        $this->assertNotContains($place->name, array_map(static fn (mixed $row): mixed => is_array($row) ? ($row['cells'][0]['value'] ?? null) : null, (array) $cardUse->json('result.rows')), 'The use of cards counts no unlock entry.');
    }

    public function test_an_ask_while_another_holds_the_lock_answers_at_once_as_decided_and_writes_nothing(): void
    {
        $as = $this->manager()['headers'];
        $door = $this->area($as);
        $reader = $this->readerAt($as, 'area', $door);
        $opens = CarbonImmutable::now()->subMinutes(10);
        $session = $this->sessionAt($door, $opens, 3600);
        $key = $this->keyOf($reader['id']);
        $holder = $this->otherConnection();
        $lock = 'access.unlock.'.$key->id;
        $holder->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$lock]);
        try {
            $before = count($this->statements);
            $started = hrtime(true);
            $until = $this->untilAt($reader);
            $seconds = (hrtime(true) - $started) / 1e9;
            $seen = array_slice($this->statements, $before);

            $this->assertMoment($opens->addHour(), $until, 'The same answer as the ask that holds the lock.');
            $this->assertLessThan(3.0, $seconds, 'The ask does not wait for the lock.');
            $taking = array_values(array_filter($seen, static fn (string $sql): bool => str_contains($sql, '"'.$lock.'"')));
            $this->assertCount(1, $taking, 'The lock is asked for once.');
            $this->assertStringContainsString('pg_try_advisory_xact_lock', $taking[0], 'It is tried, never waited for.');
            $this->assertSame(0, $this->unlockEntries($key), 'The ask that holds the lock writes the entry.');

            $this->assertNotInstanceOf(Refusal::class, $this->app->make(SessionRepository::class)->cancel($session, 'Called off'));
            $this->assertNull($this->untilAt($reader), 'An event canceled while the lock is held is answered locked by the next ask.');
            $this->assertSame(0, $this->unlockEntries($key));
        } finally {
            $holder->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$lock]);
        }
    }

    public function test_an_ask_while_unlocked_that_finds_its_entry_takes_no_lock(): void
    {
        $as = $this->manager()['headers'];
        $door = $this->area($as);
        $reader = $this->readerAt($as, 'area', $door);
        $opens = CarbonImmutable::now()->subMinutes(10);
        $this->sessionAt($door, $opens, 3600);
        $this->assertMoment($opens->addHour(), $this->untilAt($reader));

        $before = count($this->statements);
        $this->assertMoment($opens->addHour(), $this->untilAt($reader));
        $seen = array_slice($this->statements, $before);

        $this->assertSame([], array_values(array_filter($seen, static fn (string $sql): bool => str_contains($sql, '"access.unlock.'))), 'The key\'s lock is not asked for.');
        $this->assertSame(1, $this->unlockEntries($this->keyOf($reader['id'])));
    }

    public function test_a_key_that_may_not_make_the_access_check_is_told_nothing_and_an_admin_still_sees_it(): void
    {
        $as = $this->manager()['headers'];
        $door = $this->area($as);
        $added = $this->addReader($as);
        $piece = $this->stored(Hardware::class)->where('public_id', $added['id'])->sole();
        $given = [...array_values(array_filter($piece->typeOf()->preset()->permissions, static fn (Permission $permission): bool => $permission !== Permission::AccessAccessCheck)), Permission::AccessHardwareView, Permission::AccessHardwareReleaseView];
        $text = DeviceKeys::make($this->app, $piece, $this->app->make(PersonFixture::class)->person()->publicId(), $given)->text->text();
        $this->locate($as, $added['id'], 'area', $door)->assertStatus(200);
        $opens = CarbonImmutable::now()->subMinutes(10);
        $this->sessionAt($door, $opens, 3600);

        $this->assertNull($this->readUntil(['id' => $added['id'], 'key' => $text]), 'Its own read tells it nothing.');
        $this->askUnlock($text)->assertStatus(403);
        $this->assertNull($this->callOperation('GET', '/api/v1/hardware/'.$added['id'], headers: $this->withKey($text))->assertStatus(200)->json('unlockedUntil'), 'Nor its read of the hardware.');
        $this->assertSame(0, $this->unlockEntries($this->keyOf($added['id'])));
        $this->assertMoment($opens->addHour(), $this->callOperation('GET', '/api/v1/hardware/'.$added['id'], headers: $as)->assertStatus(200)->json('unlockedUntil'), 'An admin\'s read shows it.');
        $this->assertMoment($opens->addHour(), $this->itemOf($this->listed($as)['items'], $added['id'])['unlockedUntil'], 'So does an admin\'s list.');
    }

    public function test_a_reader_at_the_area_above_the_one_named_is_never_unlocked(): void
    {
        $as = $this->manager()['headers'];
        [$building, $room] = $this->chain($as, 2);
        $reader = $this->readerAt($as, 'area', $building);
        $this->sessionAt($room, CarbonImmutable::now()->subMinutes(10), 3600);

        $this->assertNull($this->untilAt($reader));
        $this->assertSame(0, $this->unlockEntries($this->keyOf($reader['id'])));
        $this->assertNull($this->itemOf($this->listed($as)['items'], $reader['id'])['unlockedUntil']);
    }

    public function test_a_door_and_a_tool_inside_a_named_area_unlock_at_its_part_s_window_and_a_door_above_every_area_at_the_event_s(): void
    {
        $as = $this->manager()['headers'];
        [$building, $room] = $this->chain($as, 2);
        $toolId = $this->tool($as, $room);
        $atBuilding = $this->readerAt($as, 'area', $building);
        $atRoom = $this->readerAt($as, 'area', $room);
        $atTool = $this->readerAt($as, 'tool', $toolId);
        $opens = CarbonImmutable::now()->addHours(3)->startOfMinute();
        $session = $this->sessionAt($room, $opens, 1800);
        [$buildingKey, $roomKey] = [$this->areaKey($building), $this->areaKey($room)];
        $tool = $this->stored(Tool::class)->where('public_id', $toolId)->firstOrFail()->id;
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->setAccess($session, new SessionAccess([$buildingKey, $roomKey], [$tool => false], 900, 900, false, [$buildingKey => 1800, $roomKey => 1800], [$tool => 1800])));
        // The two-hour session books the room for its second hour alone (EVT-25).
        $start = $opens->addMinutes(15);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SessionRepository::class)->schedule($session, new SessionSchedule(null, null, [
            new BookedAreaInput($room, $start->addHour()->toDateTimeImmutable(), $start->addHours(2)->toDateTimeImmutable()),
        ], new SessionPlaceInput(SessionPlaceType::Area), 'Held in the room for its second hour.', byMove: true)));

        $this->travelTo($opens);
        $this->assertMoment($opens->addMinutes(30), $this->untilAt($atBuilding), 'The building, above every area named, unlocks at the event\'s window.');
        $this->assertNull($this->untilAt($atRoom), 'The room waits for its part.');
        $this->assertNull($this->untilAt($atTool), 'So does a tool in it.');
        $this->travelTo($opens->addHour());
        $this->assertMoment($opens->addMinutes(90), $this->untilAt($atRoom), 'From a quarter of an hour before its part.');
        $this->assertMoment($opens->addMinutes(90), $this->untilAt($atTool));
    }

    public function test_one_entry_for_each_event_so_a_second_event_until_the_same_moment_is_recorded_as_its_own(): void
    {
        $as = $this->manager()['headers'];
        $door = $this->area($as);
        $reader = $this->readerAt($as, 'area', $door);
        $key = $this->keyOf($reader['id']);
        $opens = CarbonImmutable::now()->addHours(3);
        $first = $this->sessionAt($door, $opens, 7200);
        $second = $this->sessionAt($door, $opens->addHour(), 3600);

        $this->travelTo($opens);
        $this->assertMoment($opens->addHours(2), $this->untilAt($reader));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SessionRepository::class)->cancel($first, 'Called off'));
        $this->travelTo($opens->addHour());
        $this->assertMoment($opens->addHours(2), $this->untilAt($reader), 'The second event keeps the door unlocked until the same moment.');

        $entries = $this->stored(AccessRecord::class)->where('integration_key_id', $key->id)->where('action', AccessAction::Unlock->value)->orderBy('id')->get()->all();
        $this->assertSame([$first->id, $second->id], array_map(static fn (AccessRecord $entry): ?int => $entry->session_id, $entries), 'The second event has its own entry.');
    }

    public function test_a_reader_moved_between_two_unlocked_doors_writes_an_entry_at_each(): void
    {
        $as = $this->manager()['headers'];
        $front = $this->area($as);
        $back = $this->area($as);
        $reader = $this->readerAt($as, 'area', $front);
        $key = $this->keyOf($reader['id']);
        $opens = CarbonImmutable::now()->subMinutes(10);
        $session = $this->sessionAt($front, $opens, 3600);
        $doors = [$this->areaKey($front), $this->areaKey($back)];
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->setAccess($session, new SessionAccess($doors, [], 900, 900, false, [$doors[0] => 3600, $doors[1] => 3600])));

        $this->assertMoment($opens->addHour(), $this->untilAt($reader));
        $this->locate($as, $reader['id'], 'area', $back)->assertStatus(200);
        $this->assertMoment($opens->addHour(), $this->untilAt($reader));

        $entries = $this->stored(AccessRecord::class)->where('integration_key_id', $key->id)->where('action', AccessAction::Unlock->value)->orderBy('id')->get()->all();
        $this->assertSame([[$doors[0], $session->id], [$doors[1], $session->id]], array_map(static fn (AccessRecord $entry): array => [$entry->area_id, $entry->session_id], $entries), 'Each door has its own entry.');
    }

    public function test_an_ask_run_again_after_a_rollback_writes_the_entry_once(): void
    {
        $as = $this->manager()['headers'];
        $door = $this->area($as);
        $reader = $this->readerAt($as, 'area', $door);
        $key = $this->keyOf($reader['id']);
        $opens = CarbonImmutable::now()->subMinutes(10);
        $this->sessionAt($door, $opens, 3600);
        $name = self::UNLOCK_TRIGGER;
        $window = $this->app->make(MigrationWindow::class);
        $this->dropUnlockTrigger();
        try {
            $window->during(static function () use ($name, $key): void {
                DB::statement("CREATE SEQUENCE {$name}");
                DB::statement("CREATE FUNCTION {$name}() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN IF NEW.action = 'unlock' AND NEW.integration_key_id = {$key->id} AND nextval('{$name}') = 1 THEN RAISE EXCEPTION 'deadlock detected' USING ERRCODE = '40P01'; END IF; RETURN NEW; END \$\$");
                DB::statement("CREATE TRIGGER {$name} BEFORE INSERT ON access_records FOR EACH ROW EXECUTE FUNCTION {$name}()");
            });

            $this->assertMoment($opens->addHour(), $this->untilAt($reader));

            $this->assertSame(2, (int) DB::scalar("SELECT last_value FROM {$name}"), 'The first try was stopped and the ask run again.');
            $this->assertSame(1, $this->unlockEntries($key), 'Written once.');
        } finally {
            $this->dropUnlockTrigger();
        }
    }

    public function test_an_unlock_entrys_draft_event_is_withheld_from_a_caller_who_may_not_read_it(): void
    {
        $as = $this->manager()['headers'];
        $door = $this->area($as);
        $reader = $this->readerAt($as, 'area', $door);
        $session = $this->sessionAt($door, CarbonImmutable::now()->subMinutes(10), 3600);
        $this->untilAt($reader);
        $list = '/api/v1/accessRecords?hardwareId='.$reader['id'].'&action=unlock';
        $this->assertSame($session->public_id, $this->callOperation('GET', $list, headers: $as)->assertStatus(200)->json('items.0.session.id'), 'A published event is named.');

        $this->app->make(MigrationWindow::class)->during(static function () use ($session): void {
            DB::table('sessions')->where('id', $session->id)->update(['published_at' => null]);
        });

        $listed = $this->callOperation('GET', $list, headers: $as)->assertStatus(200);
        $this->assertCount(1, $listed->json('items'));
        $this->assertNull($listed->json('items.0.session'), 'A draft is given only to a caller who reads every event.');
    }

    public function test_the_list_of_hardware_answers_locked_under_a_mark(): void
    {
        $as = $this->manager()['headers'];
        [$building, $door] = $this->chain($as, 2);
        $reader = $this->readerAt($as, 'area', $door);
        $opens = CarbonImmutable::now()->subMinutes(10);
        $this->sessionAt($door, $opens, 3600);
        $this->assertMoment($opens->addHour(), $this->itemOf($this->listed($as)['items'], $reader['id'])['unlockedUntil']);

        foreach ([$door, $building] as $marked) {
            $this->callOperationFromRead('POST', '/api/v1/areas/'.$marked.'/takeOutOfService', ['reason' => 'Sample repair'], $as)->assertStatus(200);
            $this->assertNull($this->itemOf($this->listed($as)['items'], $reader['id'])['unlockedUntil'], 'A mark keeps it locked.');
            $this->callOperationFromRead('POST', '/api/v1/areas/'.$marked.'/returnToService', headers: $as)->assertStatus(200);
        }
        $this->assertMoment($opens->addHour(), $this->itemOf($this->listed($as)['items'], $reader['id'])['unlockedUntil']);
    }

    /**
     * A connection of its own to the run's database, outside the application, to hold a lock as another
     * read would.
     */
    private function otherConnection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * Remove the trigger on the access record, its function and its sequence, wherever they are left.
     */
    private function dropUnlockTrigger(): void
    {
        $name = self::UNLOCK_TRIGGER;
        $this->app->make(MigrationWindow::class)->during(static function () use ($name): void {
            DB::statement("DROP TRIGGER IF EXISTS {$name} ON access_records");
            DB::statement("DROP FUNCTION IF EXISTS {$name}()");
            DB::statement("DROP SEQUENCE IF EXISTS {$name}");
        });
    }

    /**
     * A session of an event at nowhere in particular whose access opens a door and keeps it unlocked from its
     * window's opening, a quarter of an hour before it starts.
     *
     * @param  string  $doorId  The door's id.
     * @param  CarbonImmutable  $opens  When the window opens.
     * @param  int  $seconds  How long the door is kept unlocked.
     * @param  bool  $publish  Whether it is published.
     * @param  bool  $private  Whether it is a private use, which is never published.
     */
    private function sessionAt(string $doorId, CarbonImmutable $opens, int $seconds, bool $publish = true, bool $private = false): Session
    {
        $details = ['private' => $private, 'registration' => SessionRegistration::None];
        $session = $this->app->make(SessionFixture::class)->event('Door night', [$this->app->make(CategoryFixture::class)->category()], new SessionPlaceInput(SessionPlaceType::Elsewhere, words: 'Sample bench'), $opens->addMinutes(15)->toDateTimeImmutable(), $details, publish: $publish && ! $private);
        $this->setUnlock($session, $doorId, $seconds);

        return $session;
    }

    /**
     * Set what a session opens: one door, kept unlocked for so long.
     *
     * @param  Session  $session  The session.
     * @param  string  $doorId  The door's id.
     * @param  int  $seconds  How long it is kept unlocked.
     */
    private function setUnlock(Session $session, string $doorId, int $seconds): void
    {
        $door = $this->areaKey($doorId);
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->setAccess($session, new SessionAccess([$door], [], 900, 900, false, [$door => $seconds])));
    }

    /**
     * Set the longest a door is kept unlocked, as the stored setting, which every process reads.
     *
     * @param  int  $seconds  The limit.
     */
    private function limit(int $seconds): void
    {
        $this->app->make(SettingFixture::class)->set(AccessSettings::DOOR_UNLOCK_MAX_SECONDS, $seconds);
        $this->app->make(StoredSettings::class)->refresh();
    }

    /**
     * Until when a reader's door is kept unlocked, as a reader learns it: its read of its own state, then its
     * unlock ask, which writes the entry and must answer the same.
     *
     * @param  array{id: string, key: string}  $reader  The reader.
     */
    private function untilAt(array $reader): mixed
    {
        $read = $this->readUntil($reader);
        $asked = $this->askUnlock($reader['key']);
        $this->assertSame(200, $asked->getStatusCode(), (string) $asked->getContent());
        $this->assertSame($read !== null, $asked->json('allowed'), 'The ask is answered as the read was.');
        if ($read !== null) {
            $this->assertMoment(CarbonImmutable::parse((string) $read), $asked->json('unlockedUntil'));
        } else {
            $this->assertNull($asked->json('unlockedUntil'));
        }

        return $asked->json('unlockedUntil');
    }

    /**
     * Until when a reader's read of its own state says its door is kept unlocked; it writes nothing.
     *
     * @param  array{id: string, key: string}  $reader  The reader.
     */
    private function readUntil(array $reader): mixed
    {
        $read = $this->current($reader['key']);
        $this->assertSame(200, $read->getStatusCode(), (string) $read->getContent());

        return $read->json('hardware.unlockedUntil');
    }

    /**
     * A page of the hardware as a caller reads it, with how many statements it cost and how many of them
     * read the spans a door is kept unlocked for.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @return array{items: list<array<string, mixed>>, statements: int, unlockReads: int}
     */
    private function listed(array $as): array
    {
        $before = count($this->statements);
        $response = $this->callOperation('GET', '/api/v1/hardware?limit=100', headers: $as)->assertStatus(200);
        $seen = array_slice($this->statements, $before);
        $items = $response->json('items');
        $this->assertIsArray($items);
        $this->assertNull($response->json('nextCursor'));

        /** @var list<array<string, mixed>> $items */
        return ['items' => $items, 'statements' => count($seen), 'unlockReads' => count(array_filter($seen, static fn (string $sql): bool => str_contains($sql, 'session_access_areas')))];
    }

    /**
     * One item of a list, by its id.
     *
     * @param  list<array<string, mixed>>  $items  The items.
     * @param  string  $id  The id.
     * @return array<string, mixed>
     */
    private function itemOf(array $items, string $id): array
    {
        foreach ($items as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }
        $this->fail('The item is not listed.');
    }

    /**
     * Assert that an answer's moment is a moment.
     *
     * @param  CarbonImmutable  $expected  The moment.
     * @param  ?string  $actual  The answer's text of it, as the JSON gave it; anything else fails.
     * @param  string  $message  What it shows.
     */
    private function assertMoment(CarbonImmutable $expected, mixed $actual, string $message = ''): void
    {
        $this->assertIsString($actual, $message);
        $this->assertTrue(CarbonImmutable::parse($actual)->equalTo($expected), $message.' Expected '.$expected->toIso8601String().', answered '.$actual.'.');
    }

    /**
     * A reader added, set up and located through the operations.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  string  $type  `tool` or `area`.
     * @param  string  $placeId  The place.
     * @return array{id: string, key: string}
     */
    private function readerAt(array $as, string $type, string $placeId): array
    {
        $reader = $this->reader($as);
        $this->locate($as, $reader['id'], $type, $placeId)->assertStatus(200);

        return $reader;
    }

    /**
     * A wall display added, set up and located at an area through the operations.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  string  $areaId  The area.
     * @return array{id: string, key: string}
     */
    private function wallDisplayAt(array $as, string $areaId): array
    {
        $id = (string) $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Wall display '.$this->ids->next()->value, 'type' => 'wallDisplay'], $as)->assertStatus(201)->json('id');
        $key = $this->keyFor($id);
        $this->locate($as, $id, 'area', $areaId)->assertStatus(200);

        return ['id' => $id, 'key' => $key];
    }

    /**
     * The key a piece of hardware holds now.
     *
     * @param  string  $hardwareId  The piece's id.
     */
    private function keyOf(string $hardwareId): IntegrationKey
    {
        return $this->stored(IntegrationKey::class)->whereNull('revoked_at')->whereIn('hardware_id', DB::table('hardware')->select('id')->where('public_id', $hardwareId))->sole();
    }

    /**
     * How many unlock entries a key has written.
     *
     * @param  IntegrationKey  $key  The key.
     */
    private function unlockEntries(IntegrationKey $key): int
    {
        return $this->stored(AccessRecord::class)->where('integration_key_id', $key->id)->where('action', AccessAction::Unlock->value)->count();
    }

    /**
     * The row key of an area, by its id.
     *
     * @param  string  $areaId  The area's id.
     */
    private function areaKey(string $areaId): int
    {
        return $this->stored(Place::class)->where('public_id', $areaId)->firstOrFail()->id;
    }
}
