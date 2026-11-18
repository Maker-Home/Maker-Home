<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Contracts\EventGround\ClassTimes;
use App\Enums\Catalogue\Permission;
use App\Enums\InstructorPay\InstructorEarningType;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\InstructorPay\EarningFigures;
use App\Services\InstructorPay\InstructorEarnings;
use App\Services\Ledger\Ledger;
use App\Services\Registrations\Registrations;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationAsk;
use Illuminate\Support\Facades\DB;

/**
 * What each instructor earned, worked out again when a fact it was worked from changes after the
 * submission (docs/design.md INS-4, P7): a refund, a seat paid, a corrected class time, a check-in changed
 * or removed by an admin, each giving one `correction` line that names the `pay` line and says what
 * changed, and a second run none; the arrangement set the one time after the submission giving the `pay`
 * lines then; a meeting added, moved or removed and a paid seat voided each pushing the job; the lines of
 * a class always totaling what it earned and never below nothing; and a figure the treasurer set standing,
 * a later change bringing it before the treasurer again as one waiting line of nothing that says what
 * changed, beside an instructor of the class not set, who is worked out again.
 */
final class EarningsWorkedOutAgainTest extends EarningsTestCase
{
    public function test_a_refund_after_the_submission_adds_one_correction_and_a_second_run_adds_none(): void
    {
        $event = $this->membersClass(price: 2500, days: 3);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->arrange($event, ['type' => 'feePercent', 'percent' => 50, 'materialsFeeCounts' => false]);
        $this->paidSeat($event);
        $refunded = $this->paidSeat($event);
        $this->submitLast($event, $teacher);
        $this->assertSame([$teacher->id => 2500], $this->totalsOf($event));

        $this->workEarnings();
        $this->refund($this->paymentOf($refunded), 2500);
        $this->assertSame(1, $this->earningJobs(), 'The refund pushes the job in its own transaction.');
        $this->workEarnings();

        [$pay, $correction] = $this->earningsOf($event)[$teacher->id];
        $this->assertSame(InstructorEarningType::Correction, $correction->type);
        $this->assertSame(-1250, $correction->amount);
        $this->assertSame($pay->id, $correction->corrects_earning_id);
        $this->assertSame('Worked out again after a change of the fees collected.', $correction->reason);
        $this->assertSame(2500, $correction->fees_collected);
        $this->assertSame([$teacher->id => 1250], $this->totalsOf($event), 'The lines total what the class now earned.');

        $this->app->make(InstructorEarnings::class)->workOutAgain($event->public_id);
        $this->assertCount(2, $this->earningsOf($event)[$teacher->id], 'A second run adds nothing.');
    }

    public function test_a_seat_paid_after_the_submission_adds_a_correction(): void
    {
        $event = $this->membersClass(price: 2000, days: 3);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->arrange($event, ['type' => 'feePercent', 'percent' => 10, 'materialsFeeCounts' => false]);
        $later = $this->adminSeatOwed($event);
        $this->submitLast($event, $teacher);
        $this->assertSame([$teacher->id => 0], $this->totalsOf($event));

        $invoice = $this->stored(Invoice::class)->whereKey($later->invoice_id)->sole();
        $paid = DB::transaction(fn (): object => $this->app->make(Ledger::class)->recordOutsidePayment($invoice, new Money(2000, $invoice->currency), LedgerOutsideMethod::Cash, now()->format('Y-m-d'), null, null));
        $this->assertInstanceOf(Payment::class, $paid);
        $this->workEarnings();

        $this->assertSame([$teacher->id => 200], $this->totalsOf($event));
        $this->assertSame(InstructorEarningType::Correction, $this->earningsOf($event)[$teacher->id][1]->type);
    }

    public function test_a_corrected_class_time_adds_a_correction(): void
    {
        [$event, [$teacher]] = $this->taughtClass();
        $this->arrange($event, ['type' => 'hourly', 'amount' => $this->amount(3600), 'hours' => 'taught']);
        $this->submitLast($event, $teacher);
        $this->assertSame([$teacher->id => 7200], $this->totalsOf($event), 'Nothing recorded: two scheduled hours.');
        $meeting = $this->meetings($event)[0];
        [, $as] = $this->signedIn([Permission::MoneyTimeEntryCorrect, Permission::MembersPersonView]);

        $this->callOperation('PUT', '/api/v1/eventMeetings/'.$meeting->public_id.'/timeEntries/'.$teacher->public_id.'/correction', [
            'startedAt' => $meeting->starts_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'stoppedAt' => $meeting->starts_at->addMinutes(90)->utc()->format('Y-m-d\TH:i:s\Z'),
            'reason' => 'Ended early.',
        ], $as)->assertStatus(200);
        $this->workEarnings();

        $this->assertSame([$teacher->id => 5400], $this->totalsOf($event));
        $this->assertSame('Worked out again after a change of the hours taught.', $this->earningsOf($event)[$teacher->id][1]->reason);
        $this->assertSame(0, $this->workEarnings(), 'No job is left.');
    }

    public function test_a_guest_count_changed_and_a_check_in_removed_by_an_admin_each_add_a_correction(): void
    {
        $event = $this->aClass(meetings: 2);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->arrange($event, ['type' => 'perAttendee', 'amount' => $this->amount(1000)]);
        [$first, $second] = $this->meetings($event);
        $stays = $this->registered($event);
        $leaves = $this->registered($event);
        $this->checkedIn($event, $stays, $first);
        $removed = $this->checkedIn($event, $leaves, $second);
        $this->submitLast($event, $teacher);
        $this->assertSame([$teacher->id => 2000], $this->totalsOf($event));

        $this->workEarnings();
        $this->callOperation('DELETE', '/api/v1/eventCheckIns/'.$removed, headers: $this->eventsAdmin())->assertStatus(204);
        $this->assertSame(1, $this->earningJobs(), 'A check-in removed is found by the registration it was made for.');
        $this->workEarnings();

        $this->assertSame([$teacher->id => 1000], $this->totalsOf($event));
        $this->assertSame('Worked out again after a change of the head count.', $this->earningsOf($event)[$teacher->id][1]->reason);
        $this->checkedIn($event, $leaves, $second);
        $this->workEarnings();
        $this->assertSame([$teacher->id => 2000], $this->totalsOf($event), 'An admin checks the person in again.');
        $this->assertCount(3, $this->earningsOf($event)[$teacher->id]);
    }

    public function test_the_one_set_after_a_submission_with_nothing_set_gives_the_pay_lines_then(): void
    {
        [$event, [$first, $second]] = $this->taughtClass(2);
        $this->submitLast($event, $first);
        $this->assertSame([], $this->earningsOf($event));

        $this->arrange($event, ['type' => 'flat', 'amount' => $this->amount(9000), 'per' => 'class', 'shares' => [['personId' => $first->public_id, 'percent' => 60], ['personId' => $second->public_id, 'percent' => 40]]]);
        $this->workEarnings();

        $this->assertSame([$first->id => 5400, $second->id => 3600], array_replace([$first->id => null, $second->id => null], $this->totalsOf($event)));
        $this->assertSame(InstructorEarningType::Pay, $this->earningsOf($event)[$first->id][0]->type);
        $this->assertCount(1, $this->earningsOf($event)[$first->id]);
        $this->assertSame(0, $this->app->make(InstructorEarnings::class)->workOutAgain($event->public_id));
    }

    public function test_a_figure_set_to_nothing_stands_and_a_refund_after_it_brings_one_waiting_line_of_nothing(): void
    {
        [$event, $teacher, $refunded] = $this->feeClass();
        $this->assertSame([$teacher->id => 2500], $this->totalsOf($event));
        $pay = $this->earningsOf($event)[$teacher->id][0];
        [, $as] = $this->treasurer();
        $this->setTo($pay, 0, $as)->assertStatus(201)->assertJsonPath('amount.amount', -2500);
        $this->assertSame([$teacher->id => 0], $this->totalsOf($event));

        $this->refund($this->paymentOf($refunded), 1000);
        $this->workEarnings();

        $this->assertSame([$teacher->id => 0], $this->totalsOf($event), 'The figure set stands.');
        $lines = $this->earningsOf($event)[$teacher->id];
        $this->assertCount(3, $lines);
        $last = $lines[2];
        $this->assertSame([InstructorEarningType::Correction, 0, $pay->id, 'A refund of $10.00 came after this was set.', 1500], [$last->type, $last->amount, $last->corrects_earning_id, $last->reason, $last->fees_collected]);
        $this->assertSame('waiting', $this->listedLine($event, $last)['status'], 'It comes before the treasurer again.');

        $this->assertSame(0, $this->app->make(InstructorEarnings::class)->workOutAgain($event->public_id), 'A second run adds none.');
        $this->assertCount(3, $this->earningsOf($event)[$teacher->id]);
    }

    public function test_a_figure_set_above_what_was_worked_out_stands_after_a_refund(): void
    {
        [$event, $teacher, $refunded] = $this->feeClass();
        [, $as] = $this->treasurer();
        $this->setTo($this->earningsOf($event)[$teacher->id][0], 3000, $as)->assertStatus(201)->assertJsonPath('amount.amount', 500);

        $this->refund($this->paymentOf($refunded), 1000);
        $this->workEarnings();

        $this->assertSame([$teacher->id => 3000], $this->totalsOf($event));
        $lines = $this->earningsOf($event)[$teacher->id];
        $this->assertCount(3, $lines);
        $this->assertSame([0, 'waiting'], [$lines[2]->amount, $this->listedLine($event, $lines[2])['status']]);
    }

    public function test_after_a_refund_an_instructor_not_set_is_worked_out_again_and_one_set_beside_them_is_not(): void
    {
        $event = $this->membersClass(price: 2500, days: 3);
        [$set, $notSet] = [$this->people->withSignIn(), $this->people->withSignIn()];
        $this->teach($event, [$set, $notSet]);
        $this->arrange($event, ['type' => 'feePercent', 'percent' => 100, 'materialsFeeCounts' => false, 'shares' => [['personId' => $set->public_id, 'percent' => 50], ['personId' => $notSet->public_id, 'percent' => 50]]]);
        $this->paidSeat($event);
        $refunded = $this->paidSeat($event);
        $this->submitLast($event, $set);
        $this->assertSame([$set->id => 2500, $notSet->id => 2500], array_replace([$set->id => null, $notSet->id => null], $this->totalsOf($event)));
        [, $as] = $this->treasurer();
        $this->setTo($this->earningsOf($event)[$set->id][0], 2000, $as)->assertStatus(201);

        $this->refund($this->paymentOf($refunded), 1000);
        $this->workEarnings();

        $this->assertSame([$set->id => 2000, $notSet->id => 2000], array_replace([$set->id => null, $notSet->id => null], $this->totalsOf($event)));
        $this->assertSame(-500, $this->earningsOf($event)[$notSet->id][1]->amount, 'Half of the refund comes off the one not set.');
        $this->assertSame(0, $this->earningsOf($event)[$set->id][2]->amount, 'The one set gets a line of nothing.');
        $this->assertSame(0, $this->app->make(InstructorEarnings::class)->workOutAgain($event->public_id));
    }

    public function test_a_correction_the_job_works_out_never_takes_a_total_below_nothing(): void
    {
        [$event, [$teacher]] = $this->taughtClass();
        $this->arrange($event, ['type' => 'hourly', 'amount' => $this->amount(3600), 'hours' => 'taught']);
        $this->submitLast($event, $teacher);
        $this->assertSame([$teacher->id => 7200], $this->totalsOf($event));

        // Times that would work out below nothing, as no class time records.
        $this->app->instance(ClassTimes::class, new class implements ClassTimes
        {
            /**
             * An hour below nothing for each instructor.
             *
             * @param  Event  $event  The class.
             * @param  list<int>  $personKeys  The instructors' row keys.
             * @return array<int, int>
             */
            #[\Override]
            public function secondsTaught(Event $event, array $personKeys): array
            {
                return array_fill_keys($personKeys, -3600);
            }
        });
        foreach ([EarningFigures::class, InstructorEarnings::class] as $holder) {
            $this->app->forgetInstance($holder);
        }
        $this->app->make(InstructorEarnings::class)->workOutAgain($event->public_id);

        $this->assertSame([$teacher->id => 0], $this->totalsOf($event), 'Taken to nothing.');
        $correction = $this->earningsOf($event)[$teacher->id][1];
        $this->assertSame([-7200, -3600], [$correction->amount, $correction->taught_seconds], 'Its facts say what the figure was worked from.');
    }

    public function test_a_meeting_added_moved_or_removed_after_the_submission_pushes_the_job(): void
    {
        $event = $this->aClass(meetings: 2);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->arrange($event, ['type' => 'flat', 'amount' => $this->amount(4000), 'per' => 'meeting']);
        $this->submitLast($event, $teacher);
        $this->assertSame([$teacher->id => 8000], $this->totalsOf($event));
        $this->workEarnings();
        [$first] = $this->meetings($event);

        $added = new EventMeeting(['event_id' => $event->id, 'starts_at' => $first->starts_at->addDays(30), 'ends_at' => $first->starts_at->addDays(30)->addHours(2)]);
        DB::transaction(static fn (): bool => $added->save());
        $this->assertSame(1, $this->earningJobs(), 'A meeting added pushes the job.');
        $this->workEarnings();
        $this->assertSame([$teacher->id => 12000], $this->totalsOf($event));
        $this->assertSame('Worked out again after a change of the meetings, the hours scheduled and the hours taught.', $this->earningsOf($event)[$teacher->id][1]->reason);

        $added->ends_at = $added->starts_at->addHours(3);
        DB::transaction(static fn (): bool => $added->save());
        $this->assertSame(1, $this->earningJobs(), 'A meeting moved pushes the job.');
        $this->workEarnings();
        $this->assertCount(2, $this->earningsOf($event)[$teacher->id], 'A flat amount for each meeting does not move with its length.');

        DB::transaction(static fn (): ?bool => $added->delete());
        $this->assertSame(1, $this->earningJobs(), 'A meeting removed is found by the class it was of.');
        $this->workEarnings();
        $this->assertSame([$teacher->id => 8000], $this->totalsOf($event));
    }

    public function test_a_paid_seat_voided_after_the_submission_pushes_the_job_and_takes_its_fee_off(): void
    {
        [$event, $teacher, $voided] = $this->feeClass();
        $this->workEarnings();
        $line = $this->stored(InvoiceLine::class)->where('for_record', $voided->public_id)->where('type', InvoiceLineType::ClassSeat->value)->sole();
        $invoice = $this->stored(Invoice::class)->whereKey($line->invoice_id)->sole();

        $made = DB::transaction(fn (): object => $this->app->make(Ledger::class)->adjust($invoice, $line, LedgerAdjustmentType::Void, 2500, 'Canceled by the admin.', null));
        $this->assertNotInstanceOf(Refusal::class, $made);
        $this->assertSame(1, $this->earningJobs(), 'The void pushes the job in its own transaction.');
        $this->workEarnings();

        $this->assertSame([$teacher->id => 0], $this->totalsOf($event));
    }

    /**
     * A class paid all of its fees, its one seat of 2500 paid, its attendance submitted.
     *
     * @return array{0: Event, 1: Person, 2: Registration} The class, its instructor and the seat.
     */
    private function feeClass(): array
    {
        $event = $this->membersClass(price: 2500, days: 3);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->arrange($event, ['type' => 'feePercent', 'percent' => 100, 'materialsFeeCounts' => false]);
        $seat = $this->paidSeat($event);
        $this->submitLast($event, $teacher);

        return [$event, $teacher, $seat];
    }

    /**
     * A line of a class as the treasurer lists it.
     *
     * @param  Event  $event  The class.
     * @param  InstructorEarning  $line  The line.
     * @return array<string, mixed>
     */
    private function listedLine(Event $event, InstructorEarning $line): array
    {
        $found = array_values(array_filter($this->listed($event), static fn (array $item): bool => $item['id'] === $line->public_id));
        $this->assertCount(1, $found);

        return $found[0];
    }

    /**
     * A member registered for a class by an admin, their seat owed and not paid.
     *
     * @param  Event  $event  The class.
     */
    private function adminSeatOwed(Event $event): Registration
    {
        $made = $this->app->make(Registrations::class)->register(new RegistrationAsk($event, $this->member(null), [], $this->people->withSignIn(), adminReason: 'Pays at the door.', withoutCharge: false));
        $this->assertNotInstanceOf(Refusal::class, $made);
        $registration = $made->registrations[0];
        $this->assertNotNull($registration->invoice_id);

        return $registration;
    }
}
