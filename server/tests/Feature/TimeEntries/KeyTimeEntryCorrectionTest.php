<?php

declare(strict_types=1);

namespace Tests\Feature\TimeEntries;

use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\TimeEntries\EventTimeEntry;
use Tests\Support\IntegrationKeys\KeyActs;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key corrects an instructor's times at a meeting (docs/design.md INS-2, API-22, AUD-1): a
 * key given the permission corrects an entry, and the entry names the key and no person, with the key as
 * its audit entry's actor. The same correction sent again leaves one entry, still the key's. The key is
 * given only to a reader who may see integration keys. A key without the permission is refused. A person's
 * correction names the person, and so does one by a personal token and one by the frontend's key beside a
 * person's token. Until the migration that keeps the key has run, a key is refused and a person's
 * correction is taken.
 */
final class KeyTimeEntryCorrectionTest extends TimeEntriesTestCase
{
    use KeyActs;

    /** What correcting an entry asks. */
    private const array CORRECTING = [Permission::MoneyTimeEntryCorrect, Permission::EventsTimeEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    public function test_a_key_corrects_an_entry_in_its_own_name_and_the_same_correction_again_leaves_one(): void
    {
        $this->freezeTime();
        [$meeting, $teacher] = $this->timedMeeting();
        $made = KeysAlone::make($this->app, $this->people, [...self::CORRECTING, Permission::SystemIntegrationKeyView]);
        $headers = KeysAlone::headers($made);

        $first = $this->correct($meeting, $teacher, $this->body($meeting), $headers)->assertStatus(200)->assertJsonPath('correction.correctedByIntegrationKeyId', $made->key->public_id);
        $second = $this->correct($meeting, $teacher, $this->body($meeting), $headers)->assertStatus(200);

        $this->assertSame($first->json(), $second->json(), 'The same correction answers the same.');
        $entry = $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->where('person_id', $teacher->id)->sole();
        $this->assertSame([null, $made->key->id], [$entry->corrected_by_person_id, $entry->corrected_by_integration_key_id]);
        $this->assertActorIsTheKey($entry->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'event_time_entries', $entry->id, 'corrected', $teacher->id);
        [, $unseeing] = $this->treasurer();
        $listed = (array) $this->listed($this->eventOf($meeting), $unseeing)->assertStatus(200)->json('items');
        $this->assertArrayNotHasKey('correctedByIntegrationKeyId', $listed[0]['correction'], 'Kept from a reader who may not see keys.');
    }

    public function test_a_key_without_the_permission_is_refused_and_a_persons_correction_names_the_person(): void
    {
        $this->freezeTime();
        [$meeting, $teacher] = $this->timedMeeting();
        $unable = KeysAlone::make($this->app, $this->people, [Permission::EventsTimeEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [$treasurer, $as] = $this->treasurer();

        $this->correct($meeting, $teacher, $this->body($meeting), KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->count(), 'Nothing is corrected.');
        $this->correct($meeting, $teacher, $this->body($meeting), $as)->assertStatus(200);

        $entry = $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->sole();
        $this->assertSame([$treasurer->id, null], [$entry->corrected_by_person_id, $entry->corrected_by_integration_key_id]);
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $this->freezeTime();
        [$first, $firstTeacher] = $this->timedMeeting();
        [$second, $secondTeacher] = $this->timedMeeting();
        [$holder, $token] = $this->signedInWithPersonalToken(self::CORRECTING, $this->personWithFactor());
        [$beside, $as] = $this->treasurer();

        $this->correct($first, $firstTeacher, $this->body($first), $token)->assertStatus(200);
        $this->correct($second, $secondTeacher, $this->body($second), $this->besideFrontendKey($as))->assertStatus(200);

        $this->assertSame([$holder->id, null], $this->correctors($first));
        $this->assertSame([$beside->id, null], $this->correctors($second));
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_correction_is_taken(): void
    {
        $this->freezeTime();
        [$first, $firstTeacher] = $this->timedMeeting();
        [$second, $secondTeacher] = $this->timedMeeting();
        $made = KeysAlone::make($this->app, $this->people, self::CORRECTING);
        [$treasurer, $as] = $this->treasurer();

        $this->whileColumnPending('event_time_entries', 'corrected_by_integration_key_id', function () use ($first, $firstTeacher, $second, $secondTeacher, $made, $as, $treasurer): void {
            $this->correct($first, $firstTeacher, $this->body($first), KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't correct time entries with an integration key until the update finishes.");
            $this->correct($second, $secondTeacher, $this->body($second), $as)->assertStatus(200);

            $this->assertSame(0, $this->stored(EventTimeEntry::class)->where('meeting_id', $first->id)->count());
            $this->assertSame($treasurer->id, $this->stored(EventTimeEntry::class)->where('meeting_id', $second->id)->sole()->corrected_by_person_id);
        });
    }

    /**
     * The meeting of a timed class and its instructor.
     *
     * @return array{0: EventMeeting, 1: Person}
     */
    private function timedMeeting(): array
    {
        [$event, $teacher] = $this->taughtClass();

        return [$this->meetings($event)[0], $teacher];
    }

    /**
     * A correction of a meeting's times to its scheduled ones.
     *
     * @param  EventMeeting  $meeting  The meeting.
     * @return array<string, string>
     */
    private function body(EventMeeting $meeting): array
    {
        return ['startedAt' => self::iso($meeting->starts_at), 'stoppedAt' => self::iso($meeting->ends_at), 'reason' => 'From the sign-in sheet.'];
    }

    /**
     * Who an entry records as having corrected it: the person and the key.
     *
     * @param  EventMeeting  $meeting  The meeting, whose one entry it is.
     * @return array{0: ?int, 1: ?int}
     */
    private function correctors(EventMeeting $meeting): array
    {
        $entry = $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->sole();

        return [$entry->corrected_by_person_id, $entry->corrected_by_integration_key_id];
    }

    /**
     * The class of a meeting.
     *
     * @param  EventMeeting  $meeting  The meeting.
     */
    private function eventOf(EventMeeting $meeting): Event
    {
        return $this->stored(Event::class)->whereKey($meeting->event_id)->sole();
    }
}
