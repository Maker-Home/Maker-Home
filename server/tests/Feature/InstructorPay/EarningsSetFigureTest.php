<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\People\Person;
use App\Services\InstructorPay\InstructorEarnings;
use Illuminate\Support\Facades\DB;

/**
 * A figure the treasurer sets for an instructor and a class, and how it stands (docs/design.md INS-5): a
 * figure equal to the total still kept as set, as an approved line of nothing; a set approving every line
 * of the instructor's for the class that waits, so the approved lines total the figure; a line of nothing only for a fact that moves the figure the
 * system works out, under each type of arrangement, and none for one that does not; a fact that came
 * before the set taken into the figure the difference is taken from, so no line says it came after; and
 * a class set to none, which has no line to set a figure on.
 */
final class EarningsSetFigureTest extends EarningsTestCase
{
    public function test_a_figure_set_equal_to_the_total_is_kept_as_set_and_a_refund_after_it_moves_nothing(): void
    {
        [$event, $teacher, $seat] = $this->feeClass();
        $pay = $this->earningsOf($event)[$teacher->id][0];
        [, $as] = $this->treasurer();

        $this->setTo($pay, 2500, $as)->assertStatus(201)->assertJsonPath('amount.amount', 0)->assertJsonPath('status', 'approved')->assertJsonPath('reason', 'The second hour was cut short.');
        $this->refund($this->paymentOf($seat), 1000);
        $this->workEarnings();

        $this->assertSame([$teacher->id => 2500], $this->totalsOf($event), 'The figure set stands.');
        $last = $this->earningsOf($event)[$teacher->id][2];
        $this->assertSame([0, 'waiting', 'A refund of $10.00 came after this was set.'], [$last->amount, $this->listedLine($event, $last)['status'], $last->reason]);
    }

    public function test_a_figure_set_equal_to_what_waits_approves_it_with_the_line_of_nothing_that_says_who_set_it(): void
    {
        [$event, $teacher] = $this->feeClass();
        [$treasurer, $as] = $this->treasurer();
        $this->assertSame([[$this->earningsOf($event)[$teacher->id][0]->public_id], 0], $this->waitingAndApproved($event), 'The pay line of 2500 waits.');

        $this->setTo($this->earningsOf($event)[$teacher->id][0], 2500, $as)->assertStatus(201)->assertJsonPath('amount.amount', 0);

        $lines = $this->earningsOf($event)[$teacher->id];
        $this->assertSame([[2500, null], [0, $treasurer->id]], array_map(static fn (InstructorEarning $line): array => [$line->amount, $line->made_by_person_id], $lines), 'One line of nothing, which names who set the figure.');
        $this->assertSame([[], 2500], $this->waitingAndApproved($event));
    }

    public function test_a_figure_set_approves_the_lines_of_nothing_that_wait(): void
    {
        [$event, $teacher, $seat] = $this->feeClass();
        [, $as] = $this->treasurer();
        $this->setTo($this->earningsOf($event)[$teacher->id][0], 0, $as)->assertStatus(201);
        foreach ([500, 300] as $amount) {
            $this->refund($this->paymentOf($seat), $amount);
            $this->workEarnings();
        }
        $waiting = array_slice($this->earningsOf($event)[$teacher->id], 2);
        $this->assertSame(['waiting', 'waiting'], array_map(fn (InstructorEarning $line): string => $this->listedLine($event, $line)['status'], $waiting));

        $this->setTo($waiting[0], 4000, $as)->assertStatus(201);

        $this->assertSame([$teacher->id => 4000], $this->totalsOf($event));
        $this->assertSame(['approved', 'approved'], array_map(fn (InstructorEarning $line): string => $this->listedLine($event, $line)['status'], $waiting), 'The treasurer has decided.');
    }

    public function test_a_fact_that_does_not_move_the_figure_brings_no_line_of_nothing(): void
    {
        $event = $this->membersClass(price: 2500, days: 3);
        [$set, $notSet] = [$this->people->withSignIn(), $this->people->withSignIn()];
        $this->teach($event, [$set, $notSet]);
        $this->arrange($event, ['type' => 'flat', 'amount' => $this->amount(6000), 'per' => 'class']);
        $seat = $this->paidSeat($event);
        $this->submitLast($event, $set);
        [, $as] = $this->treasurer();
        $this->setTo($this->earningsOf($event)[$set->id][0], 2000, $as)->assertStatus(201);

        $this->refund($this->paymentOf($seat), 1000);
        $this->workEarnings();
        $this->checkedIn($event, $seat, $this->meetings($event)[0]);
        $this->workEarnings();

        $this->assertSame([$set->id => 2000, $notSet->id => 3000], array_replace([$set->id => null, $notSet->id => null], $this->totalsOf($event)));
        $this->assertCount(2, $this->earningsOf($event)[$set->id], 'A refund and a check-in under a flat fee move nothing.');
        $this->assertCount(1, $this->earningsOf($event)[$notSet->id]);
    }

    public function test_a_flat_amount_for_each_meeting_brings_a_line_of_nothing_for_a_meeting_added(): void
    {
        $event = $this->aClass(meetings: 2);
        $teacher = $this->setClass($event, ['type' => 'flat', 'amount' => $this->amount(4000), 'per' => 'meeting']);
        $first = $this->meetings($event)[0];

        DB::transaction(static fn (): bool => new EventMeeting(['event_id' => $event->id, 'starts_at' => $first->starts_at->addDays(30), 'ends_at' => $first->starts_at->addDays(30)->addHours(2)])->save());
        $this->workEarnings();

        $this->assertLineOfNothing($event, $teacher, 'The meetings changed after this was set.');
    }

    public function test_by_the_hours_taught_a_corrected_time_brings_a_line_of_nothing_and_a_refund_none(): void
    {
        [$event, [$teacher]] = $this->taughtClass();
        $this->setClass($event, ['type' => 'hourly', 'amount' => $this->amount(3600), 'hours' => 'taught'], $teacher);
        $meeting = $this->meetings($event)[0];
        [, $as] = $this->signedIn([Permission::MoneyTimeEntryCorrect, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->checkedIn($event, $this->registered($event), $meeting);
        $this->workEarnings();
        $this->assertCount(2, $this->earningsOf($event)[$teacher->id], 'A check-in moves no pay by the hour.');

        $this->callOperationFromRead('POST', '/api/v1/eventMeetings/'.$meeting->public_id.'/timeEntries/'.$teacher->public_id.'/correct', [
            'startedAt' => $meeting->starts_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'stoppedAt' => $meeting->starts_at->addMinutes(90)->utc()->format('Y-m-d\TH:i:s\Z'),
            'reason' => 'Ended early.',
        ], $as)->assertStatus(200);
        $this->workEarnings();

        $this->assertLineOfNothing($event, $teacher, 'The hours taught changed after this was set.');
    }

    public function test_by_the_hours_scheduled_a_meeting_made_longer_brings_a_line_of_nothing(): void
    {
        [$event, [$teacher]] = $this->taughtClass();
        $this->setClass($event, ['type' => 'hourly', 'amount' => $this->amount(3600), 'hours' => 'scheduled'], $teacher);
        $meeting = $this->stored(EventMeeting::class)->whereKey($this->meetings($event)[0]->id)->sole();

        $meeting->ends_at = $meeting->ends_at->addHour();
        DB::transaction(static fn (): bool => $meeting->save());
        $this->workEarnings();

        $this->assertLineOfNothing($event, $teacher, 'The meetings changed after this was set.');
    }

    public function test_by_the_head_a_check_in_brings_a_line_of_nothing(): void
    {
        $event = $this->aClass();
        $teacher = $this->setClass($event, ['type' => 'perAttendee', 'amount' => $this->amount(800)]);

        $this->checkedIn($event, $this->registered($event), $this->meetings($event)[0]);
        $this->workEarnings();

        $this->assertLineOfNothing($event, $teacher, 'The head count went from 0 to 1 after this was set.');
    }

    public function test_a_refund_before_the_set_is_in_the_figure_and_no_line_says_it_came_after(): void
    {
        [$event, $teacher, $seat] = $this->feeClass();
        [, $as] = $this->treasurer();
        $this->workEarnings();
        $this->refund($this->paymentOf($seat), 1000);

        $this->setTo($this->earningsOf($event)[$teacher->id][0], 1500, $as)->assertStatus(201)->assertJsonPath('amount.amount', 0);
        $this->workEarnings();

        $this->assertSame([$teacher->id => 1500], $this->totalsOf($event));
        $this->assertSame([[], 1500], $this->waitingAndApproved($event), 'Nothing waits, and what is approved is the figure set.');
        $this->assertSame(-1000, $this->earningsOf($event)[$teacher->id][1]->amount, 'The refund was worked out before the set.');
        $nothing = array_values(array_filter($this->earningsOf($event)[$teacher->id], static fn (InstructorEarning $line): bool => $line->amount === 0 && $line->made_by_person_id === null));
        $this->assertSame([], array_values(array_filter($nothing, fn (InstructorEarning $line): bool => $this->listedLine($event, $line)['status'] === 'waiting')), 'No line of nothing waits: the refund came before.');
        $this->assertSame(0, $this->app->make(InstructorEarnings::class)->workOutAgain($event->public_id));
    }

    public function test_a_class_set_to_none_has_no_line_to_set_a_figure_on(): void
    {
        [$event, [$teacher]] = $this->taughtClass();
        $this->arrange($event, ['type' => 'none']);
        $this->submitLast($event, $teacher);

        $this->assertSame([], $this->listed($event), 'Its instructors teach unpaid: no line and no figure.');
    }

    /**
     * The lines of a class that wait, by id, and what its approved lines total, as the treasurer lists them.
     *
     * @param  Event  $event  The class.
     * @return array{0: list<string>, 1: int}
     */
    private function waitingAndApproved(Event $event): array
    {
        $waiting = [];
        $approved = 0;
        foreach ($this->listed($event) as $line) {
            if ($line['status'] === 'waiting') {
                $waiting[] = (string) $line['id'];
            } else {
                $approved += (int) $line['amount']['amount'];
            }
        }

        return [$waiting, $approved];
    }

    /**
     * Arrange a class, submit it, and set its one instructor's figure to 100 as the treasurer; the job of
     * the submission is worked first.
     *
     * @param  Event  $event  The class.
     * @param  array<string, mixed>  $arrangement  How it pays.
     * @param  ?Person  $teacher  Who teaches it, already set; a new person taught by it when null.
     * @return Person Its instructor.
     */
    private function setClass(Event $event, array $arrangement, ?Person $teacher = null): Person
    {
        if ($teacher === null) {
            $teacher = $this->people->withSignIn();
            $this->teach($event, [$teacher]);
        }
        $this->arrange($event, $arrangement);
        $this->submitLast($event, $teacher);
        $this->workEarnings();
        [, $as] = $this->treasurer();
        $this->setTo($this->earningsOf($event)[$teacher->id][0], 100, $as)->assertStatus(201);

        return $teacher;
    }

    /**
     * Hold that an instructor's figure set at 100 stands, with one line of nothing after it that waits and
     * says what changed, and that a second run adds none.
     *
     * @param  Event  $event  The class.
     * @param  Person  $teacher  Its instructor.
     * @param  string  $reason  What the line says.
     */
    private function assertLineOfNothing(Event $event, Person $teacher, string $reason): void
    {
        $lines = $this->earningsOf($event)[$teacher->id];
        $this->assertSame([$teacher->id => 100], $this->totalsOf($event));
        $this->assertCount(3, $lines);
        $this->assertSame([0, $reason, 'waiting'], [$lines[2]->amount, $lines[2]->reason, $this->listedLine($event, $lines[2])['status']]);
        $this->assertSame(0, $this->app->make(InstructorEarnings::class)->workOutAgain($event->public_id), 'A second run adds none.');
    }
}
