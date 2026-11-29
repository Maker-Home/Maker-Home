<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Access\AccessAction;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Models\Access\AccessRecord;
use App\Models\Areas\Area as Place;
use App\Models\Events\Event;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Tools\Tool;
use App\Services\Events\EventBook;
use App\Support\EventGround\EventAccess;
use App\Support\Events\EventPlaceInput;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventCategoryFixture;
use Database\Fixtures\EventFixture;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Areas\AreasTestCase;

/**
 * Unlocking hardware by hand, and locking it (docs/design.md HW-16, ACC-1, ACC-13, HW-5, HW-6, HW-7,
 * SEC-59, PRM-5): unlockHardware keeps the unlock on the piece's record with who made it, and the one
 * decider answers it to the piece's own read at a door and at a tool, where its first read writes the
 * access record's entry naming who unlocked it, which its list answers, a person to a caller who may see
 * their name and a key to a caller who may see integration keys; lockHardware ends it and nothing else, so an event that
 * holds the place still does; a piece that cannot be unlocked is refused with its reason, and the answer
 * says the same reason; moving, revoking and retiring end it; each change is announced as
 * `hardware.changed`; the operations ask their permissions, unlock a reauthentication and lock none, a
 * steward only in their area, and another person's id is answered as one that does not exist.
 *
 * Every moment is from a clock stopped at the start of a minute.
 */
final class HardwareUnlockTest extends AreasTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::now()->utc()->startOfMinute());
    }

    public function test_an_unlock_at_a_door_is_kept_with_who_made_it_read_by_the_piece_and_recorded_once(): void
    {
        $admin = $this->manager();
        $door = $this->area($admin['headers']);
        $reader = $this->readerAt($admin['headers'], 'area', $door);
        $before = $this->hardwareHooks($reader['id']);

        $unlocked = $this->unlock($reader['id'], 3600, $admin['headers'])->assertStatus(200);

        $this->assertSame('no-store', $unlocked->headers->get('Cache-Control'));
        $this->assertMoment(CarbonImmutable::now()->addHour(), $unlocked->json('unlock.endsAt'));
        $this->assertMoment(CarbonImmutable::now(), $unlocked->json('unlock.startedAt'));
        $this->assertSame($admin['personId'], $unlocked->json('unlock.startedBy.id'));
        $this->assertMoment(CarbonImmutable::now()->addHour(), $unlocked->json('unlockedUntil'));
        $this->assertNull($unlocked->json('unlockedFor'));
        $this->assertNull($unlocked->json('cannotUnlockReason'), 'It may be unlocked again, which replaces this one.');
        $this->assertCount($before + 1, $this->hooksOf($reader['id']), 'The piece is told at once.');
        $this->assertContains('unlock', $this->hooksOf($reader['id'])[$before]);
        $entry = DB::table('audit_entries')->where('record_type', 'hardware')->where('record_public_id', $reader['id'])->where('action', 'updated')->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame($admin['personId'], $entry->actor_person_id);

        $this->assertMoment(CarbonImmutable::now()->addHour(), $this->current($reader['key'])->assertStatus(200)->json('hardware.unlockedUntil'));
        $this->current($reader['key'])->assertStatus(200);
        $entries = $this->unlockEntries($this->keyOf($reader['id']));
        $this->assertCount(1, $entries, 'The first read writes the one entry, a later one none.');
        $this->assertSame([null, $this->areaKey($door), null, DB::table('people')->where('public_id', $admin['personId'])->value('id'), null], [$entries[0]->tool_id, $entries[0]->area_id, $entries[0]->event_id, $entries[0]->unlocked_by_person_id, $entries[0]->person_id]);

        $this->travel(3600)->seconds();
        $this->assertNull($this->current($reader['key'])->json('hardware.unlockedUntil'), 'At its end it is locked.');
    }

    public function test_an_unlock_at_a_tool_keeps_the_machine_on_for_anyone_and_a_second_replaces_the_first(): void
    {
        $admin = $this->manager();
        $tool = $this->tool($admin['headers']);
        $reader = $this->readerAt($admin['headers'], 'tool', $tool);

        $this->unlock($reader['id'], 7200, $admin['headers'])->assertStatus(200);
        $this->unlock($reader['id'], 600, $admin['headers'])->assertStatus(200);

        $this->assertMoment(CarbonImmutable::now()->addMinutes(10), $this->current($reader['key'])->json('hardware.unlockedUntil'));
        $entries = $this->unlockEntries($this->keyOf($reader['id']));
        $this->assertCount(1, $entries);
        $this->assertSame($this->stored(Tool::class)->where('public_id', $tool)->sole()->id, $entries[0]->tool_id);
    }

    public function test_lock_ends_the_admins_unlock_and_not_an_events(): void
    {
        $admin = $this->manager();
        $door = $this->area($admin['headers']);
        $reader = $this->readerAt($admin['headers'], 'area', $door);
        $event = $this->eventAt($door, CarbonImmutable::now()->subMinutes(5), 1800);
        $this->unlock($reader['id'], 7200, $admin['headers'])->assertStatus(200);
        $this->assertMoment(CarbonImmutable::now()->addHours(2), $this->current($reader['key'])->json('hardware.unlockedUntil'), 'The two spans run as one.');

        $locked = $this->lock($reader['id'], $admin['headers'])->assertStatus(200);

        $this->assertNull($locked->json('unlock'));
        $this->assertMoment(CarbonImmutable::now()->addMinutes(25), $locked->json('unlockedUntil'), 'The event still holds the door.');
        $this->assertSame($event->public_id, $locked->json('unlockedFor.id'));
        $this->assertMoment(CarbonImmutable::now()->addMinutes(25), $this->current($reader['key'])->json('hardware.unlockedUntil'));
        $entries = $this->hardwareEntries($reader['id'], 'updated');
        $this->lock($reader['id'], $admin['headers'])->assertStatus(200);
        $this->assertSame($entries, $this->hardwareEntries($reader['id'], 'updated'), 'Locking a piece with no unlock writes nothing.');
    }

    public function test_a_piece_that_cannot_be_unlocked_is_refused_with_its_reason_and_the_answer_says_the_same(): void
    {
        $admin = $this->manager();
        $as = $admin['headers'];
        $door = $this->area($as);
        $marked = $this->area($as);
        $cases = [
            'noLocation' => $this->reader($as),
            'outOfService' => $this->readerAt($as, 'area', $marked),
            'inDemonstration' => $this->readerAt($as, 'area', $door),
            'notSetUp' => $this->addReader($as),
            'revoked' => $this->readerAt($as, 'area', $door),
        ];
        $this->callOperationFromRead('POST', '/api/v1/areas/'.$marked.'/takeOutOfService', ['reason' => 'Sample repair'], $as)->assertStatus(200);
        $this->callOperationFromRead('POST', '/api/v1/hardware/'.$cases['inDemonstration']['id'].'/startDemonstration', ['name' => 'frontDoor'], $as)->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/integrationKeys/'.$this->keyOf($cases['revoked']['id'])->public_id, headers: $this->admin()['headers'])->assertSuccessful();

        foreach ($cases as $reason => $piece) {
            $this->assertSame($reason, $this->callOperation('GET', '/api/v1/hardware/'.$piece['id'], headers: $as)->assertStatus(200)->json('cannotUnlockReason'), $reason);
            $refused = $this->unlock($piece['id'], 600, $as)->assertStatus(422)->assertJsonPath('error.code', 'cannotUnlock');
            $this->assertNotSame('', (string) $refused->json('error.message'), $reason);
            $this->assertNull(DB::table('hardware')->where('public_id', $piece['id'])->value('unlock_ends_at'), $reason);
        }
        $offline = $this->readerAt($as, 'area', $door);
        $this->travel(10)->minutes();
        $this->assertSame('offline', $this->callOperation('GET', '/api/v1/hardware/'.$offline['id'], headers: $as)->json('cannotUnlockReason'));
        $this->unlock($offline['id'], 600, $as)->assertStatus(422)->assertJsonPath('error.code', 'cannotUnlock');

        $display = (string) $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Wall display '.$this->ids->next()->value, 'type' => 'wallDisplay'], $as)->assertStatus(201)->json('id');
        $this->assertSame('noLatch', $this->callOperation('GET', '/api/v1/hardware/'.$display, headers: $as)->json('cannotUnlockReason'));
        $this->unlock($display, 600, $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->lock($display, $as)->assertStatus(404);
    }

    public function test_a_time_under_a_minute_or_over_the_limit_is_refused(): void
    {
        $admin = $this->manager();
        $reader = $this->readerAt($admin['headers'], 'area', $this->area($admin['headers']));

        foreach ([59, 28801, '600', null] as $seconds) {
            $this->unlock($reader['id'], $seconds, $admin['headers'])->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['seconds']]]);
        }
        $this->unlock($reader['id'], 28800, $admin['headers'])->assertStatus(200);
    }

    public function test_moving_revoking_and_retiring_each_end_the_unlock(): void
    {
        $admin = $this->manager();
        $as = $admin['headers'];
        $door = $this->area($as);
        $moved = $this->readerAt($as, 'area', $door);
        $taken = $this->readerAt($as, 'area', $door);
        $revoked = $this->readerAt($as, 'area', $door);
        $retired = $this->readerAt($as, 'area', $door);
        foreach ([$moved, $taken, $revoked, $retired] as $reader) {
            $this->unlock($reader['id'], 3600, $as)->assertStatus(200);
        }

        $this->locate($as, $moved['id'], 'tool', $this->tool($as))->assertStatus(200)->assertJsonPath('unlock', null)->assertJsonPath('unlockedUntil', null);
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$taken['id'].'/location', headers: $as)->assertStatus(200)->assertJsonPath('unlock', null);
        $this->callOperationFromRead('DELETE', '/api/v1/integrationKeys/'.$this->keyOf($revoked['id'])->public_id, headers: $this->admin()['headers'])->assertSuccessful();
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$retired['id'], headers: $as)->assertStatus(200);

        foreach (['moved' => $moved, 'taken from its place' => $taken, 'revoked' => $revoked, 'retired' => $retired] as $how => $reader) {
            $this->assertNull(DB::table('hardware')->where('public_id', $reader['id'])->value('unlock_ends_at'), $how);
        }
        $this->assertNull($this->current($moved['key'])->json('hardware.unlockedUntil'), 'A reader unlocked at a door and moved to a tool switches nothing on.');
    }

    public function test_each_operation_asks_its_permission_and_unlock_a_reauthentication(): void
    {
        $admin = $this->manager();
        $door = $this->area($admin['headers']);
        $reader = $this->readerAt($admin['headers'], 'area', $door);
        $viewer = $this->admin([Permission::AccessHardwareView]);
        $member = $this->callers->signedIn();
        $base = '/api/v1/hardware/'.$reader['id'];

        foreach ([['/unlock', ['seconds' => 600], 'access.hardware.unlock'], ['/lock', null, 'access.hardware.unlock']] as [$verb, $body, $permission]) {
            $this->callOperationFromRead('POST', $base.$verb, $body)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
            $this->callOperationFromRead('POST', $base.$verb, $body, $viewer['headers'])->assertStatus(403)->assertJsonPath('error.permission', $permission);
            $this->callOperationFromRead('POST', $base.$verb, $body, $member['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperationFromRead('POST', $base.$verb, $body, $this->withKey($reader['key']))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->assertNull(DB::table('hardware')->where('public_id', $reader['id'])->value('unlock_ends_at'));

        $this->reauthentications->given = false;
        $this->unlock($reader['id'], 600, $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->lock($reader['id'], $admin['headers'])->assertStatus(200);
    }

    public function test_a_steward_unlocks_only_in_their_area_and_another_persons_id_is_not_found(): void
    {
        $admin = $this->manager();
        $theirs = $this->area($admin['headers']);
        $other = $this->area($admin['headers']);
        $inside = $this->readerAt($admin['headers'], 'area', $theirs);
        $outside = $this->readerAt($admin['headers'], 'area', $other);
        $steward = $this->steward($theirs);

        $this->unlock($inside['id'], 600, $steward['headers'])->assertStatus(200);
        $this->unlock($outside['id'], 600, $steward['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->lock($outside['id'], $steward['headers'])->assertStatus(403);

        $person = $this->app->make(PersonFixture::class)->person();
        $unknown = $this->unlock($this->ids->next()->value, 600, $admin['headers'])->assertStatus(404);
        $someone = $this->unlock($person->public_id, 600, $admin['headers'])->assertStatus(404);
        $this->assertSame($unknown->json('error'), $someone->json('error'), 'Another person\'s id is answered as one that does not exist.');
    }

    public function test_a_key_unlocks_as_its_permissions_allow_and_is_recorded_as_who(): void
    {
        $admin = $this->manager();
        $reader = $this->readerAt($admin['headers'], 'area', $this->area($admin['headers']));
        $key = $this->makeKey($this->admin(self::everyPermissionOf([Area::System, Area::Access]))['headers'], ['access.hardware.view', 'access.hardware.unlock']);

        $this->callOperationFromRead('POST', '/api/v1/hardware/'.$reader['id'].'/unlock', ['seconds' => 600], $this->withKey($key['key']))->assertStatus(200);

        $row = DB::table('hardware')->where('public_id', $reader['id'])->first();
        $this->assertNotNull($row);
        $this->assertNull($row->unlock_started_by_person_id);
        $this->assertSame($this->stored(IntegrationKey::class)->where('public_id', $key['id'])->sole()->id, (int) $row->unlock_started_by_integration_key_id);
        $this->current($reader['key'])->assertStatus(200);
        $this->assertSame((int) $row->unlock_started_by_integration_key_id, $this->unlockEntries($this->keyOf($reader['id']))[0]->unlocked_by_integration_key_id);
    }

    public function test_the_access_record_names_the_person_who_unlocked_only_to_a_caller_who_may_see_their_name_and_records_the_read(): void
    {
        $admin = $this->manager();
        $reader = $this->readerAt($admin['headers'], 'area', $this->area($admin['headers']));
        $this->unlock($reader['id'], 600, $admin['headers'])->assertStatus(200);
        $this->current($reader['key'])->assertStatus(200);
        $entry = $this->unlockEntries($this->keyOf($reader['id']))[0];
        $list = '/api/v1/accessRecords?hardwareId='.$reader['id'].'&action=unlock';
        $reads = $this->readsOf($admin['personId']);

        $named = $this->callOperation('GET', $list, headers: $this->admin([...self::everyPermissionOf([Area::System, Area::Access]), Permission::MembersPersonView])['headers'])->assertStatus(200);

        $this->assertAnswersAsDeclared($named);
        $this->assertSame([$entry->public_id], array_column($named->json('items'), 'id'));
        $this->assertSame([$admin['personId'], null, null, null], [$named->json('items.0.unlockedBy.id'), $named->json('items.0.unlockedByIntegrationKey'), $named->json('items.0.event'), $named->json('items.0.person')]);
        $this->assertMoment(CarbonImmutable::now()->addMinutes(10), $named->json('items.0.unlockedUntil'));
        $this->assertSame($reads + 1, $this->readsOf($admin['personId']), 'Who unlocked is a person the page names, recorded as read.');

        $withheld = $this->callOperation('GET', $list, headers: $this->manager()['headers'])->assertStatus(200);
        $this->assertSame([$entry->public_id, null], [$withheld->json('items.0.id'), $withheld->json('items.0.unlockedBy')], 'The entry is listed, and who unlocked it is held back from a caller who may not see their name.');
        $this->assertSame($reads + 1, $this->readsOf($admin['personId']), 'A person held back is not recorded as read.');
    }

    public function test_the_access_record_names_the_key_that_unlocked_only_to_a_caller_who_may_see_integration_keys(): void
    {
        $admin = $this->manager();
        $reader = $this->readerAt($admin['headers'], 'area', $this->area($admin['headers']));
        $key = $this->makeKey($this->admin(self::everyPermissionOf([Area::System, Area::Access]))['headers'], ['access.hardware.view', 'access.hardware.unlock']);
        $this->callOperationFromRead('POST', '/api/v1/hardware/'.$reader['id'].'/unlock', ['seconds' => 600], $this->withKey($key['key']))->assertStatus(200);
        $this->current($reader['key'])->assertStatus(200);
        $list = '/api/v1/accessRecords?hardwareId='.$reader['id'].'&action=unlock';
        $name = $this->stored(IntegrationKey::class)->where('public_id', $key['id'])->sole()->name;

        $named = $this->callOperation('GET', $list, headers: $this->admin([...self::everyPermissionOf([Area::System, Area::Access]), Permission::MembersPersonView])['headers'])->assertStatus(200);

        $this->assertAnswersAsDeclared($named);
        $this->assertSame([['id' => $key['id'], 'name' => $name], null], [self::withoutTags($named->json('items.0.unlockedByIntegrationKey')), $named->json('items.0.unlockedBy')]);
        $withheld = $this->callOperation('GET', $list, headers: $this->manager()['headers'])->assertStatus(200);
        $this->assertCount(1, $withheld->json('items'));
        $this->assertNull($withheld->json('items.0.unlockedByIntegrationKey'), 'No system.integrationKey.view.');
    }

    public function test_a_mark_above_a_piece_and_a_new_name_of_its_tool_are_announced_to_it_and_a_health_report_is_not(): void
    {
        $as = $this->manager()['headers'];
        [$building, $room] = $this->chain($as, 2);
        $tool = $this->tool($as, $room);
        $atTool = $this->readerAt($as, 'tool', $tool);
        $elsewhere = $this->readerAt($as, 'area', $this->area($as));

        $this->callOperationFromRead('POST', '/api/v1/areas/'.$building.'/takeOutOfService', ['reason' => 'Sample repair'], $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/tools/'.$tool, ['name' => 'Renamed tool'], $as)->assertStatus(200);
        $this->callOperation('PUT', '/api/v1/hardware/current/health', ['version' => '1.0.0', 'faults' => []], $this->withKey($atTool['key']))->assertStatus(204);

        $this->assertSame([['inService', 'outOfServiceReason', 'unlockedUntil', 'cannotUnlockReason'], ['location']], array_slice($this->hooksOf($atTool['id']), -2));
        $this->assertNotContains(['inService', 'outOfServiceReason', 'unlockedUntil', 'cannotUnlockReason'], $this->hooksOf($elsewhere['id']));
    }

    /**
     * Unlock a piece through the operation.
     *
     * @param  string  $id  The piece's id.
     * @param  int|string|null  $seconds  For how long, as sent.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function unlock(string $id, int|string|null $seconds, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/hardware/'.$id.'/unlock', ['seconds' => $seconds], $as);
    }

    /**
     * Lock a piece through the operation.
     *
     * @param  string  $id  The piece's id.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function lock(string $id, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/hardware/'.$id.'/lock', headers: $as);
    }

    /**
     * An event that keeps a door unlocked for so long from a moment.
     *
     * @param  string  $doorId  The door's id.
     * @param  CarbonImmutable  $opens  When the window opens.
     * @param  int  $seconds  How long.
     */
    private function eventAt(string $doorId, CarbonImmutable $opens, int $seconds): Event
    {
        $event = $this->app->make(EventFixture::class)->event('Door night', [$this->app->make(EventCategoryFixture::class)->category()], new EventPlaceInput(EventPlaceType::Elsewhere, words: 'Sample bench'), $opens->addMinutes(15)->toDateTimeImmutable(), ['private' => false, 'registration' => EventRegistration::None], publish: true);
        $door = $this->areaKey($doorId);
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->setAccess($event, new EventAccess([$door], [], 900, 900, false, [$door => $seconds])));

        return $event;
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
     * The key a piece of hardware holds now.
     *
     * @param  string  $hardwareId  The piece's id.
     */
    private function keyOf(string $hardwareId): IntegrationKey
    {
        return $this->stored(IntegrationKey::class)->whereNull('revoked_at')->whereIn('hardware_id', DB::table('hardware')->select('id')->where('public_id', $hardwareId))->sole();
    }

    /**
     * The unlock entries a key has written, in order.
     *
     * @param  IntegrationKey  $key  The key.
     * @return list<AccessRecord>
     */
    private function unlockEntries(IntegrationKey $key): array
    {
        return array_values($this->stored(AccessRecord::class)->where('integration_key_id', $key->id)->where('action', AccessAction::Unlock->value)->orderBy('id')->get()->all());
    }

    /**
     * How many sensitive reads of a person are recorded.
     *
     * @param  string  $personId  The person's id.
     */
    private function readsOf(string $personId): int
    {
        return DB::table('audit_entries')->where('record_public_id', $personId)->where('type', 'sensitiveRead')->count();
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

    /**
     * How many `hardware.changed` hooks name a piece.
     *
     * @param  string  $hardwareId  The piece's id.
     */
    private function hardwareHooks(string $hardwareId): int
    {
        return count($this->hooksOf($hardwareId));
    }

    /**
     * The fields each `hardware.changed` hook that names a piece says changed, in order.
     *
     * @param  string  $hardwareId  The piece's id.
     * @return list<list<string>>
     */
    private function hooksOf(string $hardwareId): array
    {
        $found = [];
        foreach ($this->hooks->announced as [$hook, $about, $fields]) {
            if ($hook === HookName::HardwareChanged && ($about['hardwareId'] ?? null) === $hardwareId) {
                $found[] = $fields;
            }
        }

        return $found;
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
}
