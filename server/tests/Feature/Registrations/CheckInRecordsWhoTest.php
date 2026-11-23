<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Registrations\EventCheckIn;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrationKeys\KeyColumnChecks;

/**
 * A check-in records who made it (docs/design.md EVT-9, EVT-34, API-22, AUD-1), the clock stopped: an
 * instructor's check-in records the instructor, and a check-in tablet's the tablet's key and no person,
 * each the actor of the check-in's audit entry; the check holds the two to one; a second check-in that
 * checks in a person who waited to sign records the second caller; and a check-in that the person's
 * signing completes keeps the one who made the row.
 */
final class CheckInRecordsWhoTest extends CheckInTabletTestCase
{
    public function test_an_instructors_check_in_records_the_instructor_and_a_tablets_the_tablets_key(): void
    {
        $this->freezeTime();
        $at = $this->classAtItsStart();
        $tablet = $this->hardwareOf();
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);
        $key = $this->keyOf($tablet);

        $byTeacher = $this->stored(EventCheckIn::class)->where('public_id', (string) $this->checkIn($at['event'], $at['registrations'][0], $this->meetings($at['event'])[0], $at['teacher'])->assertStatus(201)->json('id'))->sole();
        $byTablet = $this->stored(EventCheckIn::class)->where('public_id', (string) $this->checkIn($at['event'], $at['registrations'][1], $this->meetings($at['event'])[0], $this->asHardware($tablet))->assertStatus(201)->json('id'))->sole();

        $this->assertSame([$at['teacherPerson']->id, null], [$byTeacher->checked_in_by_person_id, $byTeacher->checked_in_by_integration_key_id]);
        $this->assertSame([null, $key->id], [$byTablet->checked_in_by_person_id, $byTablet->checked_in_by_integration_key_id]);
        $this->assertSame(['person', $at['teacherPerson']->public_id, null], $this->actorOf($byTeacher->public_id));
        $this->assertSame(['integrationKey', null, $key->public_id], $this->actorOf($byTablet->public_id));
        KeyColumnChecks::assertHeld($this, $this->app, 'event_check_ins', $byTablet->id, 'checked_in', $at['teacherPerson']->id);
    }

    public function test_a_second_check_in_of_one_who_waited_records_the_second_caller_and_a_signature_keeps_the_maker(): void
    {
        $this->freezeTime();
        $released = $this->arrivedWaiting();
        $tablet = $this->hardwareOf();
        $this->point($released['event'], $tablet['hardware']->public_id, $released['as'])->assertStatus(200);
        $this->app->make(SignedAgreementFixture::class)->sign($this->placeAgreement, $released['person']);

        $this->checkIn($released['event'], $released['registration'], $released['meeting'], $this->asHardware($tablet))->assertStatus(201)->assertJsonPath('id', $released['checkInId']);

        $row = $this->checkInNow($released['checkInId']);
        $this->assertNotNull($row->checked_in_at);
        $this->assertSame([null, $this->keyOf($tablet)->id], [$row->checked_in_by_person_id, $row->checked_in_by_integration_key_id], 'The tablet checked them in, so the instructor who made the row is no longer named.');

        $signing = $this->arrivedWaiting();
        $this->sign($this->press($signing['checkInId'], $signing['as'])->assertStatus(201))->assertStatus(200);
        $this->deliverSignatureHooks($signing['person']);
        $signed = $this->checkInNow($signing['checkInId']);
        $this->assertNotNull($signed->checked_in_at, 'Checked in by their signing.');
        $this->assertSame([$signing['teacher']->id, null], [$signed->checked_in_by_person_id, $signed->checked_in_by_integration_key_id], 'The instructor who made the row stays named.');
    }

    /**
     * The actor of a record's latest audit entry: its type, and the person's or the key's id.
     *
     * @param  string  $recordId  The record's id.
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    private function actorOf(string $recordId): array
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $recordId)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry, $recordId);

        return [(string) $entry->actor_type, $entry->actor_person_id === null ? null : (string) $entry->actor_person_id, $entry->actor_integration_key_id === null ? null : (string) $entry->actor_integration_key_id];
    }
}
