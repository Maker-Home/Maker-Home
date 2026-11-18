<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Enums\Catalogue\Permission;
use App\Enums\InstructorPay\InstructorEarningType;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Models\Events\Event;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Registrations\Registration;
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
 * lines then; the lines of a class always totaling what it earned; and the treasurer's own change never
 * undone.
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

    public function test_the_treasurers_change_is_not_undone_by_working_the_class_out_again(): void
    {
        $event = $this->membersClass(price: 2500, days: 3);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->arrange($event, ['type' => 'feePercent', 'percent' => 100, 'materialsFeeCounts' => false]);
        $refunded = $this->paidSeat($event);
        $this->submitLast($event, $teacher);
        $pay = $this->earningsOf($event)[$teacher->id][0];
        [, $as] = $this->treasurer();
        $this->callOperation('POST', '/api/v1/instructorEarnings/'.$pay->public_id.'/corrections', ['amount' => $this->amount(500), 'reason' => 'Stayed late to help.'], [...$as, 'Idempotency-Key' => 'change-'.$this->unknownId()->value])->assertStatus(201);

        $this->refund($this->paymentOf($refunded), 1000);
        $this->workEarnings();

        $this->assertSame([$teacher->id => 2500 + 500 - 1000], $this->totalsOf($event));
        $this->assertSame(3, $this->stored(InstructorEarning::class)->where('event_id', $event->id)->count());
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
