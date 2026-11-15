<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Enums\Catalogue\HookName;
use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Models\Recovery\RecoveryClosure;
use App\Services\Notifications\SequenceStepSends;
use App\Services\Recovery\RecoveryClosures;
use App\Services\Recovery\RecoveryNotices;
use App\Support\Memberships\MembershipFacts;
use Database\Fixtures\MembershipFixture;
use Illuminate\Support\Facades\DB;

/**
 * A case of a family membership's dues through its grace (docs/design.md PAY-22, PAY-23, PAY-28, PAY-29,
 * D63): two days before grace ends every person on the plan is told, the payer with the case's link and
 * the others without it, once; when the membership lapses the case has ended and the come-back starts,
 * with no link; and an admin's closing ends a case, silences it and is announced once.
 */
final class RecoveryMembershipTest extends RecoveryTestCase
{
    public function test_before_grace_ends_everyone_on_the_plan_is_told_once_and_a_lapse_starts_the_come_back(): void
    {
        ['membership' => $membership, 'payer' => $payer, 'adult' => $adult] = $this->fixture->family();
        $this->travel(20)->days();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'neverWorks', InvoiceLineKind::MembershipTerm, $membership->public_id);
        $case = $this->openCase($invoice, $charge);
        $graceEnds = MembershipFacts::addDays($this->ledgerRows->day(0), $this->fixtureGraceDays());

        $this->travel($this->fixtureGraceDays() - 2)->days();
        $this->runMoments();
        $early = [count($this->sentTo(RecoveryNotices::FINAL_NOTICE, $payer)), count($this->sentTo(RecoveryNotices::FINAL_NOTICE_HOUSEHOLD, $adult))];
        $this->travel(1)->days();
        $this->runMoments();
        $this->runMoments();
        $toPayer = $this->sentTo(RecoveryNotices::FINAL_NOTICE, $payer);
        $toAdult = $this->sentTo(RecoveryNotices::FINAL_NOTICE_HOUSEHOLD, $adult);

        $this->assertSame([0, 0], $early, 'Nothing goes before the setting\'s days.');
        $this->assertCount(1, $toPayer);
        $this->assertCount(1, $toAdult);
        $this->assertArrayHasKey('payLink', $toPayer[0]->secrets, 'The payer is sent the case\'s link.');
        $this->assertSame([], $toAdult[0]->secrets, 'The others on the plan are sent none.');
        $this->assertSame($graceEnds, $toPayer[0]->parameters['endsOn']);
        $this->assertSame([], $this->sentTo(RecoveryNotices::FINAL_NOTICE, $adult));

        $this->travel(3)->days();
        $this->runMoments();
        $this->runSteps();

        $this->assertSame(RecoveryCaseStanding::Ended, $this->standing($case));
        $this->assertSame(1, $this->hooksOfCase(HookName::RecoveryCaseClosed, $case->public_id));
        $comeBack = $this->sentTo(RecoveryNotices::COME_BACK, $payer);
        $this->assertCount(1, $comeBack, 'A lapse starts the come-back.');
        $this->assertSame([], $comeBack[0]->secrets);
        $this->assertSame(self::FRONTEND.RecoveryNotices::COME_BACK_PATH, $comeBack[0]->parameters['address']);
        $this->assertSame(['stopped'], $this->app->make(SequenceStepSends::class)->statesOf(RecoveryNotices::DUES, $case->public_id), 'The dues\' own steps stop once the case has ended.');
    }

    public function test_an_admin_s_closing_ends_a_case_silences_it_and_is_announced_once(): void
    {
        $payer = $this->people->person();
        $admin = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'tryAgainLater');
        $case = $this->openCase($invoice, $charge);
        $this->runSteps();
        $closures = $this->app->make(RecoveryClosures::class);

        $closed = DB::transaction(static fn (): mixed => $closures->close($case, $admin, 'Settled in person.'));
        $again = DB::transaction(static fn (): mixed => $closures->close($case, $admin, 'Again.'));
        $this->travel(3)->days();
        $this->runRetries();
        $this->runSteps();
        $this->runMoments();

        $this->assertInstanceOf(RecoveryClosure::class, $closed);
        $this->assertInstanceOf(RecoveryClosure::class, $again);
        $this->assertSame($closed->public_id, $again->public_id, 'A case closed already answers its closing.');
        $this->assertSame($admin->id, $closed->closed_by_person_id);
        $this->assertSame(RecoveryCaseStanding::Ended, $this->standing($case));
        $this->assertSame(1, $this->hooksOfCase(HookName::RecoveryCaseClosed, $case->public_id));
        $this->assertCount(1, $this->chargesOf($case), 'A closed case is not retried.');
        $this->assertSame([], $this->sentTo(RecoveryNotices::PAYMENT_PROBLEM, $payer));
    }

    /**
     * The grace of the fixture's plans, in days.
     */
    private function fixtureGraceDays(): int
    {
        return MembershipFixture::GRACE_DAYS;
    }
}
