<?php

declare(strict_types=1);

namespace Tests\Feature\TimeEntries;

use App\Models\People\Person;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\GuardedWrites;

/**
 * A correction of a time entry takes the tag of the entry's row in its class's entries (docs/design.md API-26,
 * INS-2), the clock stopped: refused from a tag another's change moved past, with nothing written and no audit
 * entry, and taken from the current one, answering the entry with its new version.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class TimeEntryTagsTest extends TimeEntriesTestCase
{
    use GuardedWrites;

    public function test_a_correction_is_refused_from_a_stale_tag_and_taken_from_the_current_one(): void
    {
        $this->freezeTime();
        [, $as] = $this->treasurer();

        $this->assertStaleRefusedAndCurrentTakenAsSent(['correctTimeEntry' => function (): array {
            [$class, $teacher] = $this->taughtClass();
            $meeting = $this->meetings($class)[0];

            return [
                'method' => 'PUT',
                'uri' => '/api/v1/eventMeetings/'.$meeting->public_id.'/timeEntries/'.$teacher->public_id.'/correction',
                'body' => ['startedAt' => self::iso($meeting->starts_at), 'stoppedAt' => self::iso($meeting->ends_at), 'reason' => 'From the sign-in sheet.'],
                'meanwhile' => function () use ($teacher): void {
                    DB::transaction(function () use ($teacher): void {
                        $person = $this->stored(Person::class)->whereKey($teacher->id)->firstOrFail();
                        $person->display_name = 'Renamed '.bin2hex(random_bytes(3));
                        $person->save();
                    });
                },
                'stored' => static fn (): array => DB::table('event_time_entries')->where('meeting_id', $meeting->id)->where('person_id', $teacher->id)->get()->map(static fn (object $row): array => (array) $row)->all(),
            ];
        }], $as);
    }
}
