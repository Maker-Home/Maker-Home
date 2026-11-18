<?php

declare(strict_types=1);

namespace Tests\Feature\TimeEntries;

use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\TimeEntries\EventTimeEntry;
use App\Services\Events\EventDays;
use App\Services\TimeEntries\TimeEntryAnswers;
use App\Services\TimeEntries\TimeEntryReferenceHolder;
use App\Support\Api\PageRequest;
use App\Support\People\PersonMerge;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * What Start class, End class, the correction and the list do (docs/design.md INS-1, INS-2, POR-12,
 * EVT-11, MEM-14): a press is taken from the start of the meeting's day until attendance is submitted and
 * for twelve hours after the scheduled start, at the server's moment, once; End with no Start leaves the
 * start not recorded; a correction sets both times with a reason at any time, and the audit trail keeps the
 * times before and after; the list holds every instructor at every meeting, a stored row or not, and the
 * entry of a person since taken off, in a fixed number of statements; a merge carries an entry; and the
 * record passes the audit census.
 */
final class TimeEntryOperationsTest extends TimeEntriesTestCase
{
    public function test_a_press_is_taken_on_the_meetings_day_once_and_refused_before_it_and_twelve_hours_after_the_start(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $meeting = $this->meetings($event)[0];
        $days = $this->app->make(EventDays::class);
        $dayStarts = $days->startOf($days->dayOf($meeting->starts_at));

        $this->travelTo((new \DateTimeImmutable('@'.$dayStarts->getTimestamp()))->modify('-1 minute'));
        [, $as] = $this->signedIn(person: $teacher);
        $this->press('start', $meeting, $teacher, $as)->assertStatus(422)->assertJsonPath('error.code', 'notTeachingTime')
            ->assertJsonPath('error.message', 'You can\'t start a class before the day it is on. This class is on '.$days->local($meeting->starts_at)->format('l, F j').'.');
        $this->assertSame(0, $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->count(), 'No row is made before a press is taken.');

        $this->travelTo($dayStarts);
        [, $as] = $this->signedIn(person: $teacher);
        $this->press('start', $meeting, $teacher, $as)->assertStatus(200)->assertJsonPath('startedAt', self::iso($dayStarts))
            ->assertJsonPath('scheduledStartsAt', self::iso($meeting->starts_at))->assertJsonPath('scheduledEndsAt', self::iso($meeting->ends_at));
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $this->press('start', $meeting, $teacher, $as)->assertStatus(200)->assertJsonPath('startedAt', self::iso($dayStarts));
        $this->assertSame(1, $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->count(), 'A repeat changes nothing.');

        $this->travelTo($meeting->starts_at->addHours(12)->addMinute());
        [, $as] = $this->signedIn(person: $teacher);
        $this->press('end', $meeting, $teacher, $as)->assertStatus(422)->assertJsonPath('error.code', 'notTeachingTime')
            ->assertJsonPath('error.message', 'You can\'t start or end a class more than 12 hours after its start time. An admin who manages money can correct the times.');
        $this->assertNull($this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->sole()->stopped_at);
        $this->travelBack();
    }

    public function test_end_with_no_start_leaves_the_start_not_recorded_and_a_press_after_attendance_is_submitted_is_refused(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $meeting = $this->meetings($event)[0];
        $this->travelTo($meeting->starts_at->addMinutes(30));
        [, $as] = $this->signedIn(person: $teacher);

        $this->press('end', $meeting, $teacher, $as)->assertStatus(200)->assertJsonPath('startedAt', null)->assertJsonPath('stoppedAt', self::iso($meeting->starts_at->addMinutes(30)));
        $this->press('start', $meeting, $teacher, $as)->assertStatus(200)->assertJsonPath('startedAt', null);
        $this->travelTo($meeting->starts_at->addMinutes(35));
        $this->press('end', $meeting, $teacher, $as)->assertStatus(200)->assertJsonPath('stoppedAt', self::iso($meeting->starts_at->addMinutes(30)));

        $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/attendanceSubmission', headers: $as)->assertStatus(200);
        $this->press('start', $meeting, $teacher, $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->assertNull($this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->sole()->started_at);
        $this->travelBack();
    }

    public function test_a_correction_sets_both_times_with_a_reason_at_any_time_and_the_audit_trail_keeps_before_and_after(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $meeting = $this->meetings($event)[0];
        $this->travelTo($meeting->starts_at->addMinutes(3));
        [, $as] = $this->signedIn(person: $teacher);
        $this->press('start', $meeting, $teacher, $as)->assertStatus(200);
        $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/attendanceSubmission', headers: $as)->assertStatus(200);
        $this->travelBack();
        [$treasurer, $asTreasurer] = $this->treasurer();
        $entry = $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->sole();
        $reason = 'Started on time; the phone was slow to load.';

        $this->correct($meeting, $teacher, ['startedAt' => self::iso($meeting->ends_at), 'stoppedAt' => self::iso($meeting->starts_at), 'reason' => $reason], $asTreasurer)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['stoppedAt']]]);
        $this->correct($meeting, $teacher, ['startedAt' => self::iso($meeting->starts_at), 'reason' => $reason], $asTreasurer)->assertStatus(400);
        $this->correct($meeting, $teacher, ['startedAt' => self::iso($meeting->starts_at), 'stoppedAt' => null, 'reason' => $reason, 'note' => 'x'], $asTreasurer)->assertStatus(400);
        $answer = $this->correct($meeting, $teacher, ['startedAt' => self::iso($meeting->starts_at), 'stoppedAt' => null, 'reason' => $reason], $asTreasurer)->assertStatus(200)
            ->assertJsonPath('startedAt', self::iso($meeting->starts_at))->assertJsonPath('stoppedAt', null)
            ->assertJsonPath('correction.reason', $reason)->assertJsonPath('correction.correctedBy.id', $treasurer->public_id);
        $this->assertNotNull($answer->json('correction.correctedAt'));

        $audit = DB::table('audit_entries')->where('record_public_id', $entry->public_id)->where('action', 'updated')->orderByDesc('sequence')->first();
        $this->assertNotNull($audit);
        $changes = array_column(json_decode((string) $audit->changes, true, 8, JSON_THROW_ON_ERROR), null, 'field');
        $this->assertSame([self::iso($meeting->starts_at->addMinutes(3)), self::iso($meeting->starts_at)], [self::iso(new \DateTimeImmutable((string) $changes['startedAt']['before'])), self::iso(new \DateTimeImmutable((string) $changes['startedAt']['after']))]);
        $this->assertSame($reason, $changes['correctionReason']['after']);
        $this->assertSame($treasurer->public_id, $audit->actor_person_id);
    }

    public function test_a_correction_of_a_person_who_does_not_teach_the_class_and_has_no_entry_is_not_found_and_one_who_has_no_row_gets_one(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $meeting = $this->meetings($event)[0];
        [, $asTreasurer] = $this->treasurer();
        $body = ['startedAt' => null, 'stoppedAt' => self::iso($meeting->ends_at), 'reason' => 'End class was not pressed.'];

        $this->answered($this->correct($meeting, $this->people->withSignIn(), $body, $asTreasurer), 404, 'a person who does not teach it')->assertJsonPath('error.code', 'notFound');
        $this->correct($meeting, $teacher, $body, $asTreasurer)->assertStatus(200)->assertJsonPath('startedAt', null)->assertJsonPath('stoppedAt', self::iso($meeting->ends_at));
        $this->assertSame(1, $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->where('person_id', $teacher->id)->count());
    }

    public function test_the_list_holds_every_instructor_at_every_meeting_and_one_taken_off_with_a_recorded_time(): void
    {
        $event = $this->aClass(3, 2);
        [$ann, $bob, $cy] = [$this->people->withSignIn(), $this->people->withSignIn(), $this->people->withSignIn()];
        $this->teach($event, [$ann, $bob]);
        [$first, $second] = $this->meetings($event);
        $this->travelTo($first->starts_at);
        $this->press('start', $first, $bob, $this->signedIn(person: $bob)[1])->assertStatus(200);
        $this->travelBack();
        $this->teach($event, [$ann, $cy]);
        [, $asTreasurer] = $this->treasurer();

        $items = (array) $this->listed($event, $asTreasurer)->assertStatus(200)->json('items');
        $expected = [];
        foreach ([$first, $second] as $meeting) {
            $here = $meeting->id === $first->id ? [$ann, $bob, $cy] : [$ann, $cy];
            usort($here, static fn (Person $a, Person $b): int => [$a->name, $a->id] <=> [$b->name, $b->id]);
            foreach ($here as $person) {
                $expected[] = [$meeting->public_id, $person->public_id];
            }
        }
        $this->assertSame($expected, array_map(static fn (array $item): array => [$item['meetingId'], $item['instructor']['id']], $items));
        $bobs = array_values(array_filter($items, static fn (array $item): bool => $item['instructor']['id'] === $bob->public_id));
        $this->assertSame(self::iso($first->starts_at), $bobs[0]['startedAt'], 'The time of one taken off is kept on the list.');
        $anns = array_values(array_filter($items, static fn (array $item): bool => $item['instructor']['id'] === $ann->public_id));
        $this->assertSame([null, null, null], [$anns[0]['startedAt'], $anns[0]['stoppedAt'], $anns[0]['correction']], 'An instructor with no row is listed with nothing recorded.');

        $this->listed($event, $asTreasurer, '?meetingId='.$second->public_id)->assertStatus(200)->assertJsonCount(2, 'items');
        $paged = $this->listed($event, $asTreasurer, '?limit=2')->assertStatus(200)->assertJsonCount(2, 'items');
        $this->listed($event, $asTreasurer, '?limit=2&cursor='.$paged->json('nextCursor'))->assertStatus(200)->assertJsonCount(2, 'items')->assertJsonPath('items.0.meetingId', $expected[2][0]);
        $this->listed($event, $asTreasurer, '?meetingId='.$this->meetings($this->aClass(4))[0]->public_id)->assertStatus(200)->assertJsonCount(0, 'items');
    }

    public function test_the_list_is_read_in_a_fixed_number_of_statements(): void
    {
        $small = $this->aClass(3);
        $this->teach($small, [$this->people->withSignIn()]);
        $large = $this->aClass(5, 4);
        $people = [$this->people->withSignIn(), $this->people->withSignIn(), $this->people->withSignIn()];
        $this->teach($large, $people);
        $this->travelTo($this->meetings($large)[0]->starts_at);
        foreach ($people as $person) {
            $this->press('start', $this->meetings($large)[0], $person, $this->signedIn(person: $person)[1])->assertStatus(200);
        }
        $this->travelBack();

        $this->assertSame($this->statementsOf($small), $this->statementsOf($large));
    }

    public function test_a_merge_carries_an_entry_and_who_corrected_it_and_the_record_passes_the_census(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $meeting = $this->meetings($event)[0];
        [$treasurer, $asTreasurer] = $this->treasurer();
        $this->correct($meeting, $teacher, ['startedAt' => self::iso($meeting->starts_at), 'stoppedAt' => self::iso($meeting->ends_at), 'reason' => 'Entered from the sign-in sheet.'], $asTreasurer)->assertStatus(200);
        $keptTeacher = $this->people->person();
        $keptTreasurer = $this->people->person();
        $holder = $this->app->make(TimeEntryReferenceHolder::class);

        $this->assertNull($holder->refusalToMerge(new PersonMerge($teacher, $keptTeacher, null)));
        DB::transaction(static function () use ($holder, $teacher, $keptTeacher, $treasurer, $keptTreasurer): void {
            $holder->moveReferences(new PersonMerge($teacher, $keptTeacher, null));
            $holder->moveReferences(new PersonMerge($treasurer, $keptTreasurer, null));
        });

        $stored = $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->sole();
        $this->assertSame([$keptTeacher->id, $keptTreasurer->id], [$stored->person_id, $stored->corrected_by_person_id]);
        $this->assertSame([], AuditedModelCensus::findings([EventTimeEntry::class]));
        $this->assertContains('event_time_entries', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['event_time_entries']));
    }

    /**
     * How many statements the list of a class's entries takes.
     *
     * @param  Event  $event  The class.
     */
    private function statementsOf(Event $event): int
    {
        $answers = $this->app->make(TimeEntryAnswers::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $answers->page($event, null, new PageRequest);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
