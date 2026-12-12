<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Contracts\Recovery\OpenRecoveryCaseRequest;
use App\Contracts\Recovery\RecoveryCaseRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Enums\Recovery\RecoveryCause;
use App\Models\Payments\Charge;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryCaseLine;
use App\Models\Recovery\RecoveryHold;
use App\Services\Ledger\LedgerReader;
use App\Services\Notifications\SequenceStepSends;
use App\Services\Payments\Charger;
use App\Services\Recovery\RecoveryHolds;
use App\Services\Recovery\RecoveryNotices;
use App\Services\Recovery\RecoveryRetries;
use App\Support\ActedBy;
use App\Support\Payments\ChargeOrder;
use App\Support\Recovery\RecoveryRetryKeys;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\TableText;

/**
 * The cases of failed payments, with the clock (docs/design.md PAY-21 to PAY-23, PAY-26, PAY-30, PAY-34,
 * D63, D106): a charge that failed for a reason that may work later is retried on days 3 and 7, each step
 * of its sequence goes on its day, and the day for a personal contact is announced once on day 7; every
 * later step is silent once its lines are paid; one charge for two things gives two cases, and paying one
 * leaves the other; a method that will never work is not retried; a held case sends no step and is not
 * retried, and a released one goes on; a charge that has not failed, or an invoice an import brought,
 * opens no case; and an opening rolled back leaves no case, no hook and no step.
 */
final class RecoveryCasesTest extends RecoveryTestCase
{
    public function test_a_failure_that_may_work_later_is_retried_on_days_3_and_7_with_each_step_on_its_day(): void
    {
        $payer = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'tryAgainLater');
        $this->assertSame(PaymentsChargeState::Failed, $charge->state);
        $case = $this->openCase($invoice, $charge);
        $this->assertSame(1, $this->hooksOfCase(HookName::RecoveryCaseOpened, $case->public_id));
        $this->assertSame(RecoveryCaseStanding::Retrying, $this->standing($case));

        $this->runSteps();
        $this->runRetries();
        $dayZero = [count($this->sentTo(RecoveryNotices::PAYMENT_FAILED, $payer)), count($this->chargesOf($case))];
        $this->travel(2)->days();
        $this->runSteps();
        $this->runRetries();
        $dayTwo = [count($this->sentTo(RecoveryNotices::PAYMENT_PROBLEM, $payer)), count($this->chargesOf($case))];
        $this->travel(1)->days();
        $this->runRetries();
        $this->runRetries();
        $this->runSteps();
        $dayThree = [count($this->sentTo(RecoveryNotices::PAYMENT_PROBLEM, $payer)) > 0, $this->chargeStates($case)];
        $this->travel(4)->days();
        $this->runMoments();
        $this->runMoments();
        $this->runRetries();
        $this->runSteps();

        $this->assertSame([1, 1], $dayZero, 'The first step went on the day the case opened, and nothing was retried.');
        $this->assertSame([0, 1], $dayTwo, 'Nothing more went before day 3.');
        $this->assertSame([true, [PaymentsChargeState::Failed, PaymentsChargeState::Failed]], $dayThree, 'Day 3 retried once and sent the second step.');
        $this->assertSame([PaymentsChargeState::Failed, PaymentsChargeState::Failed, PaymentsChargeState::Failed], $this->chargeStates($case), 'Day 7 retried once more.');
        $keys = array_map(static fn (Charge $charge): ?string => $charge->origin_key, $this->chargesOf($case));
        $this->assertSame([RecoveryRetryKeys::onDay($case->public_id, 3), RecoveryRetryKeys::onDay($case->public_id, 7)], array_slice($keys, 1));
        foreach (array_slice($this->chargesOf($case), 1) as $retry) {
            $this->assertSame(PaymentsChargeOrigin::RecoveryRetry, $retry->origin);
            $this->assertSame($charge->payment_method_id, $retry->payment_method_id, 'A retry is of the payer\'s own saved method.');
            $this->assertNull($retry->ordered_by_person_id);
        }
        $this->assertSame(1, $this->hooksOfCase(HookName::RecoveryCaseNeedsContact, $case->public_id), 'The day for a personal contact is announced once.');
        $this->assertSame(RecoveryCaseStanding::WithAdmins, $this->standing($case));
        $this->assertCount(1, $this->sentTo(RecoveryNotices::PAYMENT_FAILED, $payer));
        $this->assertSame(['sent', 'sent', 'sent'], $this->app->make(SequenceStepSends::class)->statesOf(RecoveryNotices::ITEM, $case->public_id));
    }

    public function test_every_message_carries_the_case_s_own_link_which_is_kept_nowhere(): void
    {
        $payer = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'payerMustAct');
        $case = $this->openCase($invoice, $charge);

        $this->runSteps();

        $sent = $this->sentTo(RecoveryNotices::PAYMENT_FAILED, $payer);
        $this->assertNotSame([], $sent, 'The payer must act, so they are told at once.');
        $link = $sent[0]->secrets['payLink'] ?? '';
        $this->assertStringStartsWith(self::FRONTEND.RecoveryNotices::LINK_PATH.'?'.RecoveryNotices::LINK_QUERY.'=', $link);
        $this->assertSame($case->public_id, $sent[0]->parameters['caseId']);
        $this->assertStringContainsString('act', $sent[0]->parameters['whatToDo']);
        $secret = substr($link, strlen(self::FRONTEND.RecoveryNotices::LINK_PATH.'?'.RecoveryNotices::LINK_QUERY.'='));
        $this->assertNotSame('', $secret);
        $this->assertFalse(TableText::anyHolds(['jobs', 'audit_entries', 'messages', 'hook_outbox', 'single_purpose_links', 'recovery_cases', 'notification_step_sends'], $secret), 'The secret is in no job, audit entry, message record, hook or row.');
        $this->assertSame(RecoveryCaseStanding::WaitingOnMember, $this->standing($case), 'A failure the payer must act on is not retried.');
    }

    public function test_every_later_step_is_silent_once_the_lines_are_paid(): void
    {
        $payer = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'tryAgainLater');
        $case = $this->openCase($invoice, $charge);
        $this->runSteps();

        $this->ledgerRows->pay($invoice);
        $this->travel(3)->days();
        $this->runRetries();
        $this->runSteps();
        $this->travel(4)->days();
        $this->runRetries();
        $this->runSteps();
        $this->runMoments();
        $this->runMoments();

        $this->assertSame(RecoveryCaseStanding::Recovered, $this->standing($case));
        $this->assertSame([PaymentsChargeState::Failed], $this->chargeStates($case), 'Nothing paid is retried.');
        $this->assertSame([], $this->sentTo(RecoveryNotices::PAYMENT_PROBLEM, $payer));
        $this->assertSame(['sent', 'stopped'], $this->app->make(SequenceStepSends::class)->statesOf(RecoveryNotices::ITEM, $case->public_id));
        $this->assertSame(1, $this->hooksOfCase(HookName::RecoveryCaseClosed, $case->public_id));
        $this->assertSame(0, $this->hooksOfCase(HookName::RecoveryCaseNeedsContact, $case->public_id));
    }

    public function test_one_charge_for_two_things_gives_two_cases_and_paying_one_leaves_the_other(): void
    {
        $payer = $this->people->person();
        $this->savedFake($payer, $this->plugin, 'neverWorks');
        $dues = $this->ledgerRows->invoice($payer, [2500], InvoiceLineType::MembershipTerm, forId: $this->unknownId()->value);
        $tote = $this->ledgerRows->invoice($payer, [800], InvoiceLineType::ItemTerm, forId: $this->unknownId()->value);
        $reader = $this->app->make(LedgerReader::class);
        $lines = [...$reader->linesOf($dues), ...$reader->linesOf($tote)];
        $charge = DB::transaction(fn (): Charge|Refusal => $this->app->make(Charger::class)->chargeSavedMethod(new ChargeOrder($payer, $lines, PaymentsChargeOrigin::Renewal, 'Sample renewal', false, 'sample:'.$this->unknownId()->value)));
        $this->assertInstanceOf(Charge::class, $charge);
        $this->work();
        $charge->refresh();

        $duesCase = $this->openCase($dues, $charge);
        $toteCase = $this->openCase($tote, $charge);
        $this->ledgerRows->pay($tote);

        $this->assertNotSame($duesCase->public_id, $toteCase->public_id);
        $this->assertSame(RecoveryCaseStanding::Recovered, $this->standing($toteCase));
        $this->assertTrue($this->standing($duesCase)->isOpen(), 'The dues stay open while the tote is put right.');
        $this->assertSame(1, $this->stored(RecoveryCaseLine::class)->where('recovery_case_id', $duesCase->id)->count());
        $this->assertSame($duesCase->public_id, $this->app->make(RecoveryCaseRepository::class)->findOpenCase(InvoiceLineType::MembershipTerm, $duesCase->for_record));
        $this->assertNull($this->app->make(RecoveryCaseRepository::class)->findOpenCase(InvoiceLineType::ItemTerm, $toteCase->for_record));
    }

    public function test_a_method_that_will_never_work_is_not_retried(): void
    {
        $payer = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'neverWorks');
        $case = $this->openCase($invoice, $charge);

        $this->travel(3)->days();
        $this->runRetries();
        $onDayThree = $this->standing($case);
        $this->travel(4)->days();
        $this->runRetries();

        $this->assertSame(RecoveryCaseStanding::WaitingOnMember, $onDayThree);
        $this->assertSame([PaymentsChargeState::Failed], $this->chargeStates($case));
        $this->assertSame(RecoveryCaseStanding::WithAdmins, $this->standing($case));
    }

    public function test_a_later_term_that_fails_while_a_case_is_open_is_added_to_it(): void
    {
        $payer = $this->people->person();
        ['invoice' => $first, 'charge' => $charge, 'forId' => $forId] = $this->chargedInvoice($payer, 'neverWorks');
        $case = $this->openCase($first, $charge);
        $second = $this->ledgerRows->invoice($payer, [2500], InvoiceLineType::ItemTerm, forId: $forId);
        $again = $this->payments->charge($second);
        $this->work();

        $answer = $this->openCase($second, $again->refresh());

        $this->assertSame($case->public_id, $answer->public_id);
        $this->assertSame(2, $this->stored(RecoveryCaseLine::class)->where('recovery_case_id', $case->id)->count());
        $this->assertSame(1, $this->hooksOfCase(HookName::RecoveryCaseOpened, $case->public_id));
    }

    public function test_a_held_case_sends_no_step_and_is_not_retried_and_a_released_one_goes_on(): void
    {
        $payer = $this->people->person();
        $admin = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'tryAgainLater');
        $case = $this->openCase($invoice, $charge);
        $this->runSteps();
        $holds = $this->app->make(RecoveryHolds::class);
        $hold = DB::transaction(static fn (): mixed => $holds->hold($case, ActedBy::person($admin), 'A hardship, by phone.'));
        $this->assertInstanceOf(RecoveryHold::class, $hold);
        $again = DB::transaction(static fn (): mixed => $holds->hold($case, ActedBy::person($admin), 'A hardship, by phone.'));
        $this->assertInstanceOf(RecoveryHold::class, $again);
        $this->assertSame($hold->public_id, $again->public_id, 'A case held already for the same reason answers its hold.');

        $this->travel(3)->days();
        $this->runRetries();
        $this->runSteps();
        $whileHeld = [$this->standing($case), count($this->chargesOf($case)), count($this->sentTo(RecoveryNotices::PAYMENT_PROBLEM, $payer))];
        DB::transaction(static fn (): mixed => $holds->release($case, ActedBy::person($admin)));
        $this->runSteps();

        $this->assertSame([RecoveryCaseStanding::WithAdmins, 1, 0], $whileHeld);
        $this->assertCount(2, $this->sentTo(RecoveryNotices::PAYMENT_FAILED, $payer), 'The released case\'s sequence starts again.');
        $this->assertNotSame(RecoveryCaseStanding::WithAdmins, $this->standing($case));
        $this->runRetries();
        $this->assertCount(2, $this->chargesOf($case), 'Released, it is retried on its due day.');
    }

    public function test_a_charge_that_has_not_failed_or_an_imported_invoice_opens_no_case(): void
    {
        $payer = $this->people->person();
        $this->savedFake($payer, $this->plugin, 'tryAgainLater');
        $invoice = $this->ledgerRows->invoice($payer, [900], InvoiceLineType::ItemTerm, forId: $this->unknownId()->value);
        $ordered = $this->payments->charge($invoice);
        $line = $this->app->make(LedgerReader::class)->linesOf($invoice)[0];
        $opening = static fn (RecoveryCause $cause, ?string $chargeId): OpenRecoveryCaseRequest => new OpenRecoveryCaseRequest($line->type, $line->for_record, $payer->public_id, [$line->public_id], $cause, $chargeId);

        $whileOrdered = $this->opened($opening(RecoveryCause::TryAgainLater, $ordered->public_id));

        $this->assertInstanceOf(Refusal::class, $whileOrdered);
        $this->assertSame('notFailed', $whileOrdered->code->value);
        $this->assertSame(0, $this->stored(RecoveryCase::class)->where('payer_person_id', $payer->id)->count());
        $other = $this->people->person();
        $foreign = $this->opened(new OpenRecoveryCaseRequest($line->type, $line->for_record, $other->public_id, [$line->public_id], RecoveryCause::NoSavedMethod));
        $this->assertInstanceOf(Refusal::class, $foreign);
        $this->assertSame('notFound', $foreign->code->value, 'A line is followed up only for its own payer.');
    }

    public function test_a_payer_with_no_saved_method_gets_a_case_that_waits_on_them(): void
    {
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [1200], InvoiceLineType::ItemTerm, forId: $this->unknownId()->value);

        $case = $this->openCase($invoice, null);
        $this->travel(3)->days();
        $this->runRetries();

        $this->assertSame(RecoveryCause::NoSavedMethod, $case->cause);
        $this->assertNull($case->failed_charge_id);
        $this->assertSame([], $this->chargesOf($case));
        $this->assertSame(RecoveryCaseStanding::WaitingOnMember, $this->standing($case));
    }

    public function test_an_opening_rolled_back_leaves_no_case_no_hook_and_no_step(): void
    {
        $payer = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'tryAgainLater');
        $line = $this->app->make(LedgerReader::class)->linesOf($invoice)[0];
        $cases = $this->app->make(RecoveryCaseRepository::class);

        try {
            DB::transaction(static function () use ($cases, $line, $payer, $charge): void {
                $cases->open(new OpenRecoveryCaseRequest($line->type, $line->for_record, $payer->public_id, [$line->public_id], RecoveryCause::TryAgainLater, $charge->public_id));

                throw new \RuntimeException('The outcome the case followed failed.');
            });
        } catch (\RuntimeException) {
        }
        $this->runSteps();

        $this->assertSame(0, $this->stored(RecoveryCase::class)->where('payer_person_id', $payer->id)->count());
        $this->assertSame(0, DB::table('hook_outbox')->where('name', HookName::RecoveryCaseOpened->value)->whereRaw("ids->>'personId' = ?", [$payer->public_id])->count());
        $this->assertSame([], $this->sentTo(RecoveryNotices::PAYMENT_FAILED, $payer));
    }

    public function test_a_retry_by_hand_made_twice_is_one_charge_recorded_under_the_admin(): void
    {
        $payer = $this->people->person();
        $admin = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'tryAgainLater');
        $case = $this->openCase($invoice, $charge);
        $retries = $this->app->make(RecoveryRetries::class);
        $jobs = $this->waiting();

        $first = DB::transaction(static fn (): Charge|Refusal|null => $retries->retryByHand($case, $admin));
        $second = DB::transaction(static fn (): Charge|Refusal|null => $retries->retryByHand($case, $admin));
        try {
            DB::transaction(static function () use ($retries, $case, $admin): void {
                $retries->retryByHand($case, $admin);

                throw new \RuntimeException('The operation failed after it.');
            });
        } catch (\RuntimeException) {
        }

        $this->assertInstanceOf(Charge::class, $first);
        $this->assertInstanceOf(Charge::class, $second);
        $this->assertSame($first->public_id, $second->public_id);
        $this->assertSame($admin->id, $first->ordered_by_person_id);
        $this->assertSame($charge->payment_method_id, $first->payment_method_id);
        $this->assertSame($jobs + 1, $this->waiting(), 'One charge, one job.');
        $this->work();
        $third = DB::transaction(static fn (): Charge|Refusal|null => $retries->retryByHand($case, $admin));
        $this->assertInstanceOf(Charge::class, $third);
        $this->assertNotSame($first->public_id, $third->public_id, 'One retry after each charge of the case.');
    }

    public function test_a_retry_of_a_case_that_is_over_is_refused(): void
    {
        $payer = $this->people->person();
        $admin = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'tryAgainLater');
        $case = $this->openCase($invoice, $charge);
        $this->ledgerRows->pay($invoice);

        $refused = DB::transaction(fn (): Charge|Refusal|null => $this->app->make(RecoveryRetries::class)->retryByHand($case, $admin));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('caseNotOpen', $refused->code->value);
    }

    public function test_a_retry_that_succeeds_recovers_the_case_and_announces_it_once(): void
    {
        $payer = $this->people->person();
        $admin = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'tryAgainLater');
        $case = $this->openCase($invoice, $charge);
        $this->savedFake($payer, $this->plugin, 'succeeded');
        $this->work();

        $this->runMoments();

        $this->assertSame(RecoveryCaseStanding::Recovered, $this->standing($case));
        $this->assertSame([PaymentsChargeState::Failed, PaymentsChargeState::Succeeded], $this->chargeStates($case));
        $this->assertSame(1, $this->hooksOfCase(HookName::RecoveryCaseClosed, $case->public_id));
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
        $refused = DB::transaction(fn (): Charge|Refusal|null => $this->app->make(RecoveryRetries::class)->retryByHand($case, $admin));
        $this->assertInstanceOf(Refusal::class, $refused);
    }
}
