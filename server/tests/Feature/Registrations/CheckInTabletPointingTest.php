<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\ActorContext;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Models\Hardware\Hardware;
use App\Models\People\Person;
use App\Services\Hardware\HardwareService;
use App\Support\People\NewPerson;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\IntegrationKeys\KeyActs;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Pointing a check-in tablet at a class and releasing it (docs/design.md HW-11, API-22, AUD-1), the clock
 * stopped: an instructor points an idle tablet at their own class and is recorded as who did it, a repeat
 * changes nothing, and releasing clears the pointing, a second release writing nothing; an admin who checks
 * people in to every class points one at any class; an integration key given the permission points one and
 * is recorded as who did it, with the key as the audit entry's actor; an instructor of another class is
 * refused naming the permission; a tablet that reaches another class is taken, a reader and a retired
 * tablet are refused to an instructor, who reaches neither, and a class canceled, which its instructor reaches no more,
 * or whose window has closed takes no tablet; a merge moves who pointed a tablet to the person kept; the
 * list names each tablet not retired, by name, saying nothing of another class but that a tablet is not
 * idle, and where a tablet is located and where it stands only to a caller who may see hardware; and a
 * tablet's own key lists no tablet, points no other and releases none, itself included.
 */
final class CheckInTabletPointingTest extends CheckInTabletTestCase
{
    use KeyActs;

    public function test_an_instructor_points_an_idle_tablet_at_their_class_a_repeat_changes_nothing_and_a_release_clears_it(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->hardwareOf();
        $id = $tablet['hardware']->public_id;
        $before = $this->entries($id);

        $this->point($at['event'], $id, $at['teacher'])->assertStatus(200)->assertExactJson([
            'hardwareId' => $id, 'name' => $tablet['hardware']->name, 'pointedHere' => true, 'available' => false,
        ])->assertHeader('Cache-Control', 'no-store');
        $this->point($at['event'], $id, $at['teacher'])->assertStatus(200)->assertJsonPath('pointedHere', true);

        $stored = $this->stored(Hardware::class)->whereKey($tablet['hardware']->id)->sole();
        $this->assertSame([$at['event']->id, $at['teacherPerson']->id, null], [$stored->pointed_event_id, $stored->pointed_by_person_id, $stored->pointed_by_integration_key_id]);
        $this->assertEquals(now()->toImmutable()->utc(), $stored->pointed_at);
        $this->assertSame(1, $this->entries($id) - $before, 'One entry for the pointing, none for the repeat.');
        $this->release($at['event'], $id, $at['teacher'])->assertStatus(204);
        $this->release($at['event'], $id, $at['teacher'])->assertStatus(204);
        $cleared = $this->stored(Hardware::class)->whereKey($tablet['hardware']->id)->sole();
        $this->assertSame([null, null, null, null], [$cleared->pointed_event_id, $cleared->pointed_at, $cleared->pointed_by_person_id, $cleared->pointed_by_integration_key_id]);
        $this->assertSame(2, $this->entries($id) - $before, 'One entry for the release, none for the second.');
    }

    public function test_an_admin_points_at_any_class_and_an_instructor_of_another_class_is_refused(): void
    {
        [$at, $other] = $this->classesAtTheirStart(2);
        $tablet = $this->hardwareOf();
        [$admin, $asAdmin] = $this->signedIn([Permission::EventsCheckInSignatureRequestCreate, Permission::EventsCheckInTabletCreate, Permission::EventsCheckInTabletDelete, Permission::EventsCheckInTabletView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView]);

        $this->point($at['event'], $tablet['hardware']->public_id, $other['teacher'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/events/'.$at['event']->public_id.'/checkInTablets', headers: $other['teacher'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->release($at['event'], $tablet['hardware']->public_id, $other['teacher'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($this->stored(Hardware::class)->whereKey($tablet['hardware']->id)->value('pointed_event_id'));
        $this->point($at['event'], $tablet['hardware']->public_id, $asAdmin)->assertStatus(200)->assertJsonPath('pointedHere', true);

        $stored = $this->stored(Hardware::class)->whereKey($tablet['hardware']->id)->sole();
        $this->assertSame([$at['event']->id, $admin->id, null], [$stored->pointed_event_id, $stored->pointed_by_person_id, $stored->pointed_by_integration_key_id]);
        $this->release($at['event'], $tablet['hardware']->public_id, $other['teacher'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($at['event']->id, $this->stored(Hardware::class)->whereKey($tablet['hardware']->id)->value('pointed_event_id'), 'Another class\'s instructor releases nothing.');
    }

    public function test_a_key_given_the_permission_points_and_releases_a_tablet_in_its_own_name(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->hardwareOf();
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsCheckInSignatureRequestCreate, Permission::EventsCheckInTabletCreate, Permission::EventsCheckInTabletDelete, Permission::EventsCheckInTabletView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView]);
        $unable = KeysAlone::make($this->app, $this->people, [Permission::EventsEventRosterView]);

        $this->point($at['event'], $tablet['hardware']->public_id, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->point($at['event'], $tablet['hardware']->public_id, KeysAlone::headers($made))->assertStatus(200)->assertJsonPath('pointedHere', true);

        $stored = $this->stored(Hardware::class)->whereKey($tablet['hardware']->id)->sole();
        $this->assertSame([null, $made->key->id], [$stored->pointed_by_person_id, $stored->pointed_by_integration_key_id]);
        $this->assertActorIsTheKey($tablet['hardware']->public_id, $made);
        $this->release($at['event'], $tablet['hardware']->public_id, KeysAlone::headers($made))->assertStatus(204);
        $this->assertNull($this->stored(Hardware::class)->whereKey($tablet['hardware']->id)->value('pointed_event_id'));
    }

    public function test_a_tablet_taken_a_reader_a_retired_tablet_and_a_class_canceled_or_over_are_refused(): void
    {
        [$at, $other] = $this->classesAtTheirStart(2);
        $tablet = $this->hardwareOf();
        $reader = $this->hardwareOf(HardwareType::Reader);
        $retired = $this->hardwareOf();
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(HardwareService::class)->retire($retired['hardware']));
        $this->point($other['event'], $tablet['hardware']->public_id, $other['teacher'])->assertStatus(200);

        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(409)->assertJsonPath('error.code', 'takenByAnother');
        $this->point($at['event'], $reader['hardware']->public_id, $at['teacher'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->point($at['event'], $retired['hardware']->public_id, $at['teacher'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->release($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(204);
        $this->assertSame($other['event']->id, $this->stored(Hardware::class)->whereKey($tablet['hardware']->id)->value('pointed_event_id'), 'A release at another class leaves it pointed.');
        $idle = $this->hardwareOf();
        [, $admin] = $this->signedIn([Permission::EventsCheckInSignatureRequestCreate, Permission::EventsCheckInTabletCreate, Permission::EventsCheckInTabletDelete, Permission::EventsCheckInTabletView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView]);
        $this->cancelClass($at['event']);
        $this->point($at['event'], $idle['hardware']->public_id, $at['teacher'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->point($at['event'], $idle['hardware']->public_id, $admin)->assertStatus(409)->assertJsonPath('error.code', 'eventCanceled');
        $meeting = $this->meetings($other['event'])[0];
        $this->travelTo($meeting->ends_at->addSeconds((int) $this->stored(Event::class)->whereKey($other['event']->id)->value('access_ends_after_seconds')));
        [, $later] = $this->signedIn(person: $other['teacherPerson']);
        $this->point($other['event'], $idle['hardware']->public_id, $later)->assertStatus(409)->assertJsonPath('error.code', 'eventEnded');
        $this->assertNull($this->stored(Hardware::class)->whereKey($idle['hardware']->id)->value('pointed_event_id'));
    }

    public function test_the_list_names_each_tablet_not_retired_and_nothing_of_another_class(): void
    {
        [$at, $other] = $this->classesAtTheirStart(2);
        $here = $this->hardwareOf();
        $there = $this->hardwareOf();
        $idle = $this->hardwareOf();
        $retired = $this->hardwareOf();
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(HardwareService::class)->retire($retired['hardware']));
        $this->hardwareOf(HardwareType::Reader);
        $this->point($at['event'], $here['hardware']->public_id, $at['teacher'])->assertStatus(200);
        $this->point($other['event'], $there['hardware']->public_id, $other['teacher'])->assertStatus(200);

        $listed = $this->callOperation('GET', '/api/v1/events/'.$at['event']->public_id.'/checkInTablets', headers: $at['teacher'])->assertStatus(200)->assertHeader('Cache-Control', 'no-store');

        $mine = array_values(array_filter((array) $listed->json('items'), static fn (array $item): bool => in_array($item['hardwareId'], [$here['hardware']->public_id, $there['hardware']->public_id, $idle['hardware']->public_id, $retired['hardware']->public_id], true)));
        $byId = array_column($mine, null, 'hardwareId');
        $this->assertCount(3, $mine, 'The retired tablet and the reader are left out.');
        $this->assertSame([true, false], [$byId[$here['hardware']->public_id]['pointedHere'], $byId[$here['hardware']->public_id]['available']]);
        $this->assertSame([false, false], [$byId[$there['hardware']->public_id]['pointedHere'], $byId[$there['hardware']->public_id]['available']]);
        $this->assertSame([false, true], [$byId[$idle['hardware']->public_id]['pointedHere'], $byId[$idle['hardware']->public_id]['available']]);
        $this->assertSame(['etag', 'hardwareId', 'name', 'pointedHere', 'available'], array_keys($byId[$there['hardware']->public_id]), 'Nothing is said of the class another tablet reaches, nor where a tablet is to an instructor.');
        $names = array_column((array) $listed->json('items'), 'name');
        $sorted = $names;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $names, 'By name.');
    }

    public function test_where_a_tablet_is_and_where_it_stands_are_given_only_to_a_caller_who_may_see_hardware(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->hardwareOf();
        [, $admin] = $this->signedIn([Permission::EventsCheckInSignatureRequestCreate, Permission::EventsCheckInTabletCreate, Permission::EventsCheckInTabletDelete, Permission::EventsCheckInTabletView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::AccessHardwareView, Permission::AccessHardwareReleaseView]);
        $path = '/api/v1/events/'.$at['event']->public_id.'/checkInTablets';

        $seen = array_column((array) $this->callOperation('GET', $path, headers: $admin)->assertStatus(200)->json('items'), null, 'hardwareId');
        $unseen = array_column((array) $this->callOperation('GET', $path, headers: $at['teacher'])->assertStatus(200)->json('items'), null, 'hardwareId');

        $this->assertSame(['hardwareId' => $tablet['hardware']->public_id, 'name' => $tablet['hardware']->name, 'location' => null, 'status' => 'online', 'pointedHere' => false, 'available' => true], ApiTestCase::withoutTags($seen[$tablet['hardware']->public_id]));
        $this->assertSame(['hardwareId' => $tablet['hardware']->public_id, 'name' => $tablet['hardware']->name, 'pointedHere' => false, 'available' => true], ApiTestCase::withoutTags($unseen[$tablet['hardware']->public_id]));
    }

    public function test_a_tablets_own_key_lists_no_tablet_points_no_other_and_releases_none(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->hardwareOf();
        $idle = $this->hardwareOf();
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);
        $as = $this->asHardware($tablet);

        $this->callOperation('GET', '/api/v1/events/'.$at['event']->public_id.'/checkInTablets', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->point($at['event'], $idle['hardware']->public_id, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->release($at['event'], $tablet['hardware']->public_id, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertNull($this->stored(Hardware::class)->whereKey($idle['hardware']->id)->value('pointed_event_id'), 'The idle tablet stays idle.');
        $this->assertSame($at['event']->id, $this->stored(Hardware::class)->whereKey($tablet['hardware']->id)->value('pointed_event_id'), 'The tablet stays pointed.');
        $this->search($at['event'], $this->tailOf($at['people'][0]), $this->asHardware($tablet))->assertStatus(200);
    }

    public function test_a_merge_moves_who_pointed_a_tablet_to_the_person_kept(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->hardwareOf();
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);
        $tail = bin2hex(random_bytes(4));
        $kept = $this->app->make(PersonRecords::class)->create(new NewPerson(legalName: "Sample Person {$tail}", dateOfBirth: new \DateTimeImmutable((string) $at['teacherPerson']->date_of_birth), email: "kept-{$tail}@example.org"));

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $at['teacherPerson'], $at['teacherPerson']));

        $this->assertSame($kept->id, $this->stored(Hardware::class)->whereKey($tablet['hardware']->id)->value('pointed_by_person_id'));
    }

    /**
     * How many audit entries of a change the trail holds about a piece.
     *
     * @param  string  $publicId  The piece's id.
     */
    private function entries(string $publicId): int
    {
        return DB::table('audit_entries')->where('record_type', 'hardware')->where('record_public_id', $publicId)->where('action', 'updated')->count();
    }
}
