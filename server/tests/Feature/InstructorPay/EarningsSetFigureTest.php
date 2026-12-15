<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Enums\Catalogue\Permission;
use App\Models\InstructorPay\PersonEarning;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\InstructorPay\PersonEarnings;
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
        [$session, $teacher, $seat] = $this->feeClass();
        $pay = $this->earningsOf($session)[$teacher->id][0];
        [, $as] = $this->treasurer();

        $this->setTo($pay, 2500, $as)->assertStatus(201)->assertJsonPath('amount.amount', 0)->assertJsonPath('status', 'approved')->assertJsonPath('reason', 'The second hour was cut short.');
        $this->refund($this->paymentOf($seat), 1000);
        $this->workEarnings();

        $this->assertSame([$teacher->id => 2500], $this->totalsOf($session), 'The figure set stands.');
        $last = $this->earningsOf($session)[$teacher->id][2];
        $this->assertSame([0, 'waiting', 'A refund of $10.00 came after this was set.'], [$last->amount, $this->listedLine($session, $last)['status'], $last->reason]);
    }

    public function test_a_figure_set_equal_to_what_waits_approves_it_with_the_line_of_nothing_that_says_who_set_it(): void
    {
        [$session, $teacher] = $this->feeClass();
        [$treasurer, $as] = $this->treasurer();
        $this->assertSame([[$this->earningsOf($session)[$teacher->id][0]->public_id], 0], $this->waitingAndApproved($session), 'The pay line of 2500 waits.');

        $this->setTo($this->earningsOf($session)[$teacher->id][0], 2500, $as)->assertStatus(201)->assertJsonPath('amount.amount', 0);

        $lines = $this->earningsOf($session)[$teacher->id];
        $this->assertSame([[2500, null], [0, $treasurer->id]], array_map(static fn (PersonEarning $line): array => [$line->amount, $line->made_by_person_id], $lines), 'One line of nothing, which names who set the figure.');
        $this->assertSame([[], 2500], $this->waitingAndApproved($session));
    }

    public function test_a_figure_set_approves_the_lines_of_nothing_that_wait(): void
    {
        [$session, $teacher, $seat] = $this->feeClass();
        [, $as] = $this->treasurer();
        $this->setTo($this->earningsOf($session)[$teacher->id][0], 0, $as)->assertStatus(201);
        foreach ([500, 300] as $amount) {
            $this->refund($this->paymentOf($seat), $amount);
            $this->workEarnings();
        }
        $waiting = array_slice($this->earningsOf($session)[$teacher->id], 2);
        $this->assertSame(['waiting', 'waiting'], array_map(fn (PersonEarning $line): string => $this->listedLine($session, $line)['status'], $waiting));

        $this->setTo($waiting[0], 4000, $as)->assertStatus(201);

        $this->assertSame([$teacher->id => 4000], $this->totalsOf($session));
        $this->assertSame(['approved', 'approved'], array_map(fn (PersonEarning $line): string => $this->listedLine($session, $line)['status'], $waiting), 'The treasurer has decided.');
    }

    public function test_a_fact_that_does_not_move_the_figure_brings_no_line_of_nothing(): void
    {
        $session = $this->membersClass(price: 2500, days: 3);
        [$set, $notSet] = [$this->people->withSignIn(), $this->people->withSignIn()];
        $this->teach($session, [$set, $notSet]);
        $this->arrange($session, ['type' => 'flat', 'amount' => $this->amount(6000)]);
        $seat = $this->paidSeat($session);
        $this->submitLast($session, $set);
        [, $as] = $this->treasurer();
        $this->setTo($this->earningsOf($session)[$set->id][0], 2000, $as)->assertStatus(201);

        $this->refund($this->paymentOf($seat), 1000);
        $this->workEarnings();
        $this->checkedIn($session, $seat);
        $this->workEarnings();

        $this->assertSame([$set->id => 2000, $notSet->id => 3000], array_replace([$set->id => null, $notSet->id => null], $this->totalsOf($session)));
        $this->assertCount(2, $this->earningsOf($session)[$set->id], 'A refund and a check-in under a flat fee move nothing.');
        $this->assertCount(1, $this->earningsOf($session)[$notSet->id]);
    }

    public function test_by_the_hours_taught_a_corrected_time_brings_a_line_of_nothing_and_a_refund_none(): void
    {
        [$session, [$teacher]] = $this->taughtClass();
        $this->setClass($session, ['type' => 'hourly', 'amount' => $this->amount(3600), 'hours' => 'taught'], $teacher);
        [, $as] = $this->signedIn([Permission::MoneyTimeEntryCorrect, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $this->checkedIn($session, $this->registered($session));
        $this->workEarnings();
        $this->assertCount(2, $this->earningsOf($session)[$teacher->id], 'A check-in moves no pay by the hour.');

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/timeEntries/'.$teacher->public_id.'/correct', [
            'startedAt' => $session->starts_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'stoppedAt' => $session->starts_at->addMinutes(90)->utc()->format('Y-m-d\TH:i:s\Z'),
            'reason' => 'Ended early.',
        ], $as)->assertStatus(200);
        $this->workEarnings();

        $this->assertLineOfNothing($session, $teacher, 'The hours taught changed after this was set.');
    }

    public function test_by_the_hours_scheduled_a_class_made_longer_brings_a_line_of_nothing(): void
    {
        [$session, [$teacher]] = $this->taughtClass();
        $this->setClass($session, ['type' => 'hourly', 'amount' => $this->amount(3600), 'hours' => 'scheduled'], $teacher);
        $stored = $this->stored(Session::class)->whereKey($session->id)->sole();

        $stored->ends_at = $stored->ends_at->addHour();
        DB::transaction(static fn (): bool => $stored->save());
        $this->workEarnings();

        $this->assertLineOfNothing($session, $teacher, 'The class\'s times changed after this was set.');
    }

    public function test_by_the_head_a_check_in_brings_a_line_of_nothing(): void
    {
        $session = $this->aClass();
        $teacher = $this->setClass($session, ['type' => 'perAttendee', 'amount' => $this->amount(800)]);

        $this->checkedIn($session, $this->registered($session));
        $this->workEarnings();

        $this->assertLineOfNothing($session, $teacher, 'The head count went from 0 to 1 after this was set.');
    }

    public function test_a_refund_before_the_set_is_in_the_figure_and_no_line_says_it_came_after(): void
    {
        [$session, $teacher, $seat] = $this->feeClass();
        [, $as] = $this->treasurer();
        $this->workEarnings();
        $this->refund($this->paymentOf($seat), 1000);

        $this->setTo($this->earningsOf($session)[$teacher->id][0], 1500, $as)->assertStatus(201)->assertJsonPath('amount.amount', 0);
        $this->workEarnings();

        $this->assertSame([$teacher->id => 1500], $this->totalsOf($session));
        $this->assertSame([[], 1500], $this->waitingAndApproved($session), 'Nothing waits, and what is approved is the figure set.');
        $this->assertSame(-1000, $this->earningsOf($session)[$teacher->id][1]->amount, 'The refund was worked out before the set.');
        $nothing = array_values(array_filter($this->earningsOf($session)[$teacher->id], static fn (PersonEarning $line): bool => $line->amount === 0 && $line->made_by_person_id === null));
        $this->assertSame([], array_values(array_filter($nothing, fn (PersonEarning $line): bool => $this->listedLine($session, $line)['status'] === 'waiting')), 'No line of nothing waits: the refund came before.');
        $this->assertSame(0, $this->app->make(PersonEarnings::class)->workOutAgain($session->public_id));
    }

    public function test_a_class_set_to_none_has_no_line_to_set_a_figure_on(): void
    {
        [$session, [$teacher]] = $this->taughtClass();
        $this->arrange($session, ['type' => 'none']);
        $this->submitLast($session, $teacher);

        $this->assertSame([], $this->listed($session), 'Its instructors teach unpaid: no line and no figure.');
    }

    /**
     * The lines of a class that wait, by id, and what its approved lines total, as the treasurer lists them.
     *
     * @param  Session  $session  The class.
     * @return array{0: list<string>, 1: int}
     */
    private function waitingAndApproved(Session $session): array
    {
        $waiting = [];
        $approved = 0;
        foreach ($this->listed($session) as $line) {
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
     * @param  Session  $session  The class.
     * @param  array<string, mixed>  $arrangement  How it pays.
     * @param  ?Person  $teacher  Who teaches it, already set; a new person taught by it when null.
     * @return Person Its instructor.
     */
    private function setClass(Session $session, array $arrangement, ?Person $teacher = null): Person
    {
        if ($teacher === null) {
            $teacher = $this->people->withSignIn();
            $this->teach($session, [$teacher]);
        }
        $this->arrange($session, $arrangement);
        $this->submitLast($session, $teacher);
        $this->workEarnings();
        [, $as] = $this->treasurer();
        $this->setTo($this->earningsOf($session)[$teacher->id][0], 100, $as)->assertStatus(201);

        return $teacher;
    }

    /**
     * Hold that an instructor's figure set at 100 stands, with one line of nothing after it that waits and
     * says what changed, and that a second run adds none.
     *
     * @param  Session  $session  The class.
     * @param  Person  $teacher  Its instructor.
     * @param  string  $reason  What the line says.
     */
    private function assertLineOfNothing(Session $session, Person $teacher, string $reason): void
    {
        $lines = $this->earningsOf($session)[$teacher->id];
        $this->assertSame([$teacher->id => 100], $this->totalsOf($session));
        $this->assertCount(3, $lines);
        $this->assertSame([0, $reason, 'waiting'], [$lines[2]->amount, $lines[2]->reason, $this->listedLine($session, $lines[2])['status']]);
        $this->assertSame(0, $this->app->make(PersonEarnings::class)->workOutAgain($session->public_id), 'A second run adds none.');
    }
}
