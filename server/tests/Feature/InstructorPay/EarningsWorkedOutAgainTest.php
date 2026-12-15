<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Contracts\Sessions\TaughtTimes;
use App\Enums\Catalogue\Permission;
use App\Enums\InstructorPay\PersonEarningType;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerExternalMethod;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\InstructorPay\EarningFigures;
use App\Services\InstructorPay\PersonEarnings;
use App\Services\Ledger\Ledger;
use App\Services\Registrations\Registrations;
use App\Support\ActedBy;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationAsk;
use Illuminate\Support\Facades\DB;

/**
 * What each instructor earned, worked out again when a fact it was worked from changes after the
 * submission (docs/design.md INS-4, P7): a refund, a seat paid, a corrected class time, a check-in changed
 * or removed by an admin, each giving one `correction` line that names the `pay` line and says what
 * changed, and a second run none; the arrangement set the one time after the submission giving the `pay`
 * lines then; the session moved and a paid seat voided each pushing the job; the lines of
 * a class always totaling what it earned and never below nothing; and a figure the treasurer set standing,
 * a later change bringing it before the treasurer again as one waiting line of nothing that says what
 * changed, beside an instructor of the class not set, who is worked out again.
 */
final class EarningsWorkedOutAgainTest extends EarningsTestCase
{
    public function test_a_refund_after_the_submission_adds_one_correction_and_a_second_run_adds_none(): void
    {
        $session = $this->membersClass(price: 2500, days: 3);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $this->arrange($session, ['type' => 'feePercent', 'percent' => 50, 'materialsFeeCounts' => false]);
        $this->paidSeat($session);
        $refunded = $this->paidSeat($session);
        $this->submitLast($session, $teacher);
        $this->assertSame([$teacher->id => 2500], $this->totalsOf($session));

        $this->workEarnings();
        $this->refund($this->paymentOf($refunded), 2500);
        $this->assertSame(1, $this->earningJobs(), 'The refund pushes the job in its own transaction.');
        $this->workEarnings();

        [$pay, $correction] = $this->earningsOf($session)[$teacher->id];
        $this->assertSame(PersonEarningType::Correction, $correction->type);
        $this->assertSame(-1250, $correction->amount);
        $this->assertSame($pay->id, $correction->corrects_earning_id);
        $this->assertSame('Worked out again after a change of the fees collected.', $correction->reason);
        $this->assertSame(2500, $correction->fees_collected);
        $this->assertSame([$teacher->id => 1250], $this->totalsOf($session), 'The lines total what the class now earned.');

        $this->app->make(PersonEarnings::class)->workOutAgain($session->public_id);
        $this->assertCount(2, $this->earningsOf($session)[$teacher->id], 'A second run adds nothing.');
    }

    public function test_a_seat_paid_after_the_submission_adds_a_correction(): void
    {
        $session = $this->membersClass(price: 2000, days: 3);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $this->arrange($session, ['type' => 'feePercent', 'percent' => 10, 'materialsFeeCounts' => false]);
        $later = $this->adminSeatOwed($session);
        $this->submitLast($session, $teacher);
        $this->assertSame([$teacher->id => 0], $this->totalsOf($session));

        $invoice = $this->stored(Invoice::class)->whereKey($later->invoice_id)->sole();
        $paid = DB::transaction(fn (): object => $this->app->make(Ledger::class)->recordExternalPayment($invoice, new Money(2000, $invoice->currency), LedgerExternalMethod::Cash, now()->format('Y-m-d'), null, ActedBy::system()));
        $this->assertInstanceOf(Payment::class, $paid);
        $this->workEarnings();

        $this->assertSame([$teacher->id => 200], $this->totalsOf($session));
        $this->assertSame(PersonEarningType::Correction, $this->earningsOf($session)[$teacher->id][1]->type);
    }

    public function test_a_corrected_class_time_adds_a_correction(): void
    {
        [$session, [$teacher]] = $this->taughtClass();
        $this->arrange($session, ['type' => 'hourly', 'amount' => $this->amount(3600), 'hours' => 'taught']);
        $this->submitLast($session, $teacher);
        $this->assertSame([$teacher->id => 7200], $this->totalsOf($session), 'Nothing recorded: two scheduled hours.');
        [, $as] = $this->signedIn([Permission::MoneyTimeEntryCorrect, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/timeEntries/'.$teacher->public_id.'/correct', [
            'startedAt' => $session->starts_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'stoppedAt' => $session->starts_at->addMinutes(90)->utc()->format('Y-m-d\TH:i:s\Z'),
            'reason' => 'Ended early.',
        ], $as)->assertStatus(200);
        $this->workEarnings();

        $this->assertSame([$teacher->id => 5400], $this->totalsOf($session));
        $this->assertSame('Worked out again after a change of the hours taught.', $this->earningsOf($session)[$teacher->id][1]->reason);
        $this->assertSame(0, $this->workEarnings(), 'No job is left.');
    }

    public function test_a_guest_count_changed_and_a_check_in_removed_by_an_admin_each_add_a_correction(): void
    {
        $session = $this->aClass();
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $this->arrange($session, ['type' => 'perAttendee', 'amount' => $this->amount(1000)]);
        $stays = $this->registered($session);
        $leaves = $this->registered($session);
        $this->checkedIn($session, $stays);
        $removed = $this->checkedIn($session, $leaves);
        $this->submitLast($session, $teacher);
        $this->assertSame([$teacher->id => 2000], $this->totalsOf($session));

        $this->workEarnings();
        $this->callOperationFromRead('DELETE', '/api/v1/checkIns/'.$removed, headers: $this->sessionsAdmin())->assertStatus(204);
        $this->assertSame(1, $this->earningJobs(), 'A check-in removed is found by the registration it was made for.');
        $this->workEarnings();

        $this->assertSame([$teacher->id => 1000], $this->totalsOf($session));
        $this->assertSame('Worked out again after a change of the head count.', $this->earningsOf($session)[$teacher->id][1]->reason);
        $this->checkedIn($session, $leaves);
        $this->workEarnings();
        $this->assertSame([$teacher->id => 2000], $this->totalsOf($session), 'An admin checks the person in again.');
        $this->assertCount(3, $this->earningsOf($session)[$teacher->id]);
    }

    public function test_the_one_set_after_a_submission_with_nothing_set_gives_the_pay_lines_then(): void
    {
        [$session, [$first, $second]] = $this->taughtClass(2);
        $this->submitLast($session, $first);
        $this->assertSame([], $this->earningsOf($session));

        $this->arrange($session, ['type' => 'flat', 'amount' => $this->amount(9000), 'shares' => [['personId' => $first->public_id, 'percent' => 60], ['personId' => $second->public_id, 'percent' => 40]]]);
        $this->workEarnings();

        $this->assertSame([$first->id => 5400, $second->id => 3600], array_replace([$first->id => null, $second->id => null], $this->totalsOf($session)));
        $this->assertSame(PersonEarningType::Pay, $this->earningsOf($session)[$first->id][0]->type);
        $this->assertCount(1, $this->earningsOf($session)[$first->id]);
        $this->assertSame(0, $this->app->make(PersonEarnings::class)->workOutAgain($session->public_id));
    }

    public function test_a_figure_set_to_nothing_stands_and_a_refund_after_it_brings_one_waiting_line_of_nothing(): void
    {
        [$session, $teacher, $refunded] = $this->feeClass();
        $this->assertSame([$teacher->id => 2500], $this->totalsOf($session));
        $pay = $this->earningsOf($session)[$teacher->id][0];
        [, $as] = $this->treasurer();
        $this->setTo($pay, 0, $as)->assertStatus(201)->assertJsonPath('amount.amount', -2500);
        $this->assertSame([$teacher->id => 0], $this->totalsOf($session));

        $this->refund($this->paymentOf($refunded), 1000);
        $this->workEarnings();

        $this->assertSame([$teacher->id => 0], $this->totalsOf($session), 'The figure set stands.');
        $lines = $this->earningsOf($session)[$teacher->id];
        $this->assertCount(3, $lines);
        $last = $lines[2];
        $this->assertSame([PersonEarningType::Correction, 0, $pay->id, 'A refund of $10.00 came after this was set.', 1500], [$last->type, $last->amount, $last->corrects_earning_id, $last->reason, $last->fees_collected]);
        $this->assertSame('waiting', $this->listedLine($session, $last)['status'], 'It comes before the treasurer again.');

        $this->assertSame(0, $this->app->make(PersonEarnings::class)->workOutAgain($session->public_id), 'A second run adds none.');
        $this->assertCount(3, $this->earningsOf($session)[$teacher->id]);
    }

    public function test_a_figure_set_above_what_was_worked_out_stands_after_a_refund(): void
    {
        [$session, $teacher, $refunded] = $this->feeClass();
        [, $as] = $this->treasurer();
        $this->setTo($this->earningsOf($session)[$teacher->id][0], 3000, $as)->assertStatus(201)->assertJsonPath('amount.amount', 500);

        $this->refund($this->paymentOf($refunded), 1000);
        $this->workEarnings();

        $this->assertSame([$teacher->id => 3000], $this->totalsOf($session));
        $lines = $this->earningsOf($session)[$teacher->id];
        $this->assertCount(3, $lines);
        $this->assertSame([0, 'waiting'], [$lines[2]->amount, $this->listedLine($session, $lines[2])['status']]);
    }

    public function test_after_a_refund_an_instructor_not_set_is_worked_out_again_and_one_set_beside_them_is_not(): void
    {
        $session = $this->membersClass(price: 2500, days: 3);
        [$set, $notSet] = [$this->people->withSignIn(), $this->people->withSignIn()];
        $this->teach($session, [$set, $notSet]);
        $this->arrange($session, ['type' => 'feePercent', 'percent' => 100, 'materialsFeeCounts' => false, 'shares' => [['personId' => $set->public_id, 'percent' => 50], ['personId' => $notSet->public_id, 'percent' => 50]]]);
        $this->paidSeat($session);
        $refunded = $this->paidSeat($session);
        $this->submitLast($session, $set);
        $this->assertSame([$set->id => 2500, $notSet->id => 2500], array_replace([$set->id => null, $notSet->id => null], $this->totalsOf($session)));
        [, $as] = $this->treasurer();
        $this->setTo($this->earningsOf($session)[$set->id][0], 2000, $as)->assertStatus(201);

        $this->refund($this->paymentOf($refunded), 1000);
        $this->workEarnings();

        $this->assertSame([$set->id => 2000, $notSet->id => 2000], array_replace([$set->id => null, $notSet->id => null], $this->totalsOf($session)));
        $this->assertSame(-500, $this->earningsOf($session)[$notSet->id][1]->amount, 'Half of the refund comes off the one not set.');
        $this->assertSame(0, $this->earningsOf($session)[$set->id][2]->amount, 'The one set gets a line of nothing.');
        $this->assertSame(0, $this->app->make(PersonEarnings::class)->workOutAgain($session->public_id));
    }

    public function test_a_correction_the_job_works_out_never_takes_a_total_below_nothing(): void
    {
        [$session, [$teacher]] = $this->taughtClass();
        $this->arrange($session, ['type' => 'hourly', 'amount' => $this->amount(3600), 'hours' => 'taught']);
        $this->submitLast($session, $teacher);
        $this->assertSame([$teacher->id => 7200], $this->totalsOf($session));

        // Times that would work out below nothing, as no class time records.
        $this->swap(TaughtTimes::class, new class implements TaughtTimes
        {
            /**
             * An hour below nothing for each instructor.
             *
             * @param  Session  $session  The class.
             * @param  list<int>  $personKeys  The instructors' row keys.
             * @return array<int, int>
             */
            #[\Override]
            public function getSecondsTaught(Session $session, array $personKeys): array
            {
                return array_fill_keys($personKeys, -3600);
            }

            /**
             * An hour below nothing for each instructor of each class.
             *
             * @param  array<int, list<int>>  $personKeys  The instructors of each class.
             * @return array<int, array<int, int>>
             */
            #[\Override]
            public function getSecondsTaughtByClass(array $personKeys): array
            {
                return array_map(static fn (array $people): array => array_fill_keys($people, -3600), $personKeys);
            }

            /**
             * Every time recorded.
             *
             * @param  array<int, list<int>>  $personKeys  The instructors of each class.
             * @return array<int, list<int>>
             */
            #[\Override]
            public function listNotRecordedByClass(array $personKeys): array
            {
                return [];
            }
        });
        foreach ([EarningFigures::class, PersonEarnings::class] as $holder) {
            $this->app->forgetInstance($holder);
        }
        $this->app->make(PersonEarnings::class)->workOutAgain($session->public_id);

        $this->assertSame([$teacher->id => 0], $this->totalsOf($session), 'Taken to nothing.');
        $correction = $this->earningsOf($session)[$teacher->id][1];
        $this->assertSame([-7200, -3600], [$correction->amount, $correction->taught_seconds], 'Its facts say what the figure was worked from.');
    }

    public function test_the_class_moved_after_the_submission_pushes_the_job(): void
    {
        $session = $this->aClass();
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $this->arrange($session, ['type' => 'hourly', 'amount' => $this->amount(1000), 'hours' => 'scheduled']);
        $this->submitLast($session, $teacher);
        $this->assertSame([$teacher->id => 2000], $this->totalsOf($session));
        $this->workEarnings();

        DB::transaction(function () use ($session): void {
            $stored = $this->stored(Session::class)->whereKey($session->id)->lockForUpdate()->sole();
            $stored->ends_at = $stored->ends_at->addHour();
            $stored->save();
        });
        $this->assertSame(1, $this->earningJobs(), 'The class moved pushes the job.');
        $this->workEarnings();

        $this->assertSame([$teacher->id => 3000], $this->totalsOf($session));
        $this->assertSame('Worked out again after a change of the hours scheduled and the hours taught.', $this->earningsOf($session)[$teacher->id][1]->reason);
    }

    public function test_a_paid_seat_voided_after_the_submission_pushes_the_job_and_takes_its_fee_off(): void
    {
        [$session, $teacher, $voided] = $this->feeClass();
        $this->workEarnings();
        $line = $this->stored(InvoiceLine::class)->where('for_record', $voided->public_id)->where('type', InvoiceLineType::ClassSeat->value)->sole();
        $invoice = $this->stored(Invoice::class)->whereKey($line->invoice_id)->sole();

        $made = DB::transaction(fn (): object => $this->app->make(Ledger::class)->adjust($invoice, $line, LedgerAdjustmentType::Void, 2500, 'Canceled by the admin.', ActedBy::system()));
        $this->assertNotInstanceOf(Refusal::class, $made);
        $this->assertSame(1, $this->earningJobs(), 'The void pushes the job in its own transaction.');
        $this->workEarnings();

        $this->assertSame([$teacher->id => 0], $this->totalsOf($session));
    }

    /**
     * A member registered for a class by an admin, their seat owed and not paid.
     *
     * @param  Session  $session  The class.
     */
    private function adminSeatOwed(Session $session): Registration
    {
        $made = $this->app->make(Registrations::class)->register(new RegistrationAsk($session, $this->member(null), [], $this->people->withSignIn(), adminReason: 'Pays at the door.', withoutCharge: false));
        $this->assertNotInstanceOf(Refusal::class, $made);
        $registration = $made->registrations[0];
        $this->assertNotNull($registration->invoice_id);

        return $registration;
    }
}
