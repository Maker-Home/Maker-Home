<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Enums\Catalogue\HookName;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Models\Ledger\Credit;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Recovery\RecoveryRetries;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * A case's retries spend the payer's credit first (docs/design.md PAY-32, PAY-21, PAY-34), as every charge
 * does: credit that came in after the case opened pays its lines as far as it goes and the card is charged
 * the rest, on the schedule and by an admin's hand alike; where the credit pays them all, nothing is charged
 * and the case is recovered at once; a retry made twice spends it once; and paying the case's invoice with
 * the saved method, the credit covering it, recovers the case. Payments, so each case has its test.
 */
final class RecoveryCreditTest extends RecoveryTestCase
{
    public function test_a_scheduled_retry_spends_the_credit_first_and_charges_the_card_the_rest(): void
    {
        $payer = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'tryAgainLater');
        $case = $this->openCase($invoice, $charge);
        $this->given($payer, 1000);

        $this->travel(3)->days();
        $this->runRetries();

        $retries = $this->chargesOf($case);
        $this->assertCount(2, $retries);
        $this->assertSame(1500, $retries[1]->amount, 'The card is charged what the credit left.');
        $this->assertSame([0, 1500], [$this->reader()->spendableTotal($payer), $this->reader()->view($invoice)->owed()]);
    }

    public function test_a_retry_by_hand_the_credit_covers_charges_nothing_and_recovers_the_case_at_once(): void
    {
        $payer = $this->people->person();
        $admin = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'tryAgainLater');
        $case = $this->openCase($invoice, $charge);
        $this->given($payer, 3000);
        $retries = $this->app->make(RecoveryRetries::class);

        $paid = DB::transaction(static fn (): Charge|Refusal|null => $retries->retryByHand($case, $admin));
        $again = DB::transaction(static fn (): Charge|Refusal|null => $retries->retryByHand($case, $admin));

        $this->assertNull($paid);
        $this->assertInstanceOf(Refusal::class, $again);
        $this->assertSame('caseNotOpen', $again->code->value);
        $this->assertCount(1, $this->chargesOf($case), 'Nothing more is charged.');
        $this->assertSame([RecoveryCaseStanding::Recovered, 500, 0], [$this->standing($case), $this->reader()->spendableTotal($payer), $this->reader()->view($invoice)->owed()]);
        $this->assertSame(1, $this->hooksOfCase(HookName::RecoveryCaseClosed, $case->public_id), 'The case is announced over once.');
    }

    public function test_a_retry_by_hand_made_twice_spends_the_credit_once(): void
    {
        $payer = $this->people->person();
        $admin = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'tryAgainLater');
        $case = $this->openCase($invoice, $charge);
        $this->given($payer, 600);
        $retries = $this->app->make(RecoveryRetries::class);

        $first = DB::transaction(static fn (): Charge|Refusal|null => $retries->retryByHand($case, $admin));
        $this->given($payer, 400);
        $second = DB::transaction(static fn (): Charge|Refusal|null => $retries->retryByHand($case, $admin));

        $this->assertInstanceOf(Charge::class, $first);
        $this->assertInstanceOf(Charge::class, $second);
        $this->assertSame([$first->public_id, 1900], [$second->public_id, $first->amount]);
        $this->assertSame([400, 1900], [$this->reader()->spendableTotal($payer), $this->reader()->view($invoice)->owed()], 'The second press spends nothing beside the charge on its way.');
    }

    public function test_paying_the_cases_invoice_with_credit_that_covers_it_recovers_the_case(): void
    {
        $payer = $this->people->withSignIn();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'tryAgainLater');
        $case = $this->openCase($invoice, $charge);
        $this->given($payer, 2500);
        [, $as] = $this->signedIn(person: $payer);

        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/savedMethodCharges', null, [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])
            ->assertStatus(202)->assertJsonPath('charge', null)->assertJsonPath('creditApplied.amount', 2500);

        $this->assertSame([RecoveryCaseStanding::Recovered, 1], [$this->standing($case), count($this->chargesOf($case))]);
    }

    /**
     * Give a person credit to spend.
     *
     * @param  Person  $person  The person.
     * @param  int  $amount  How much, in minor units.
     */
    private function given(Person $person, int $amount): void
    {
        $this->assertInstanceOf(Credit::class, DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($person, $this->ledgerRows->money($amount), 'A sample credit.')));
    }

    /**
     * The ledger's reader.
     */
    private function reader(): LedgerReader
    {
        return $this->app->make(LedgerReader::class);
    }
}
