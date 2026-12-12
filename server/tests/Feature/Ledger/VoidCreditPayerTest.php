<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Contracts\People\HouseholdRepository;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Models\Ledger\Credit;
use App\Models\Ledger\InvoiceAdjustment;
use App\Services\Ledger\LedgerReader;
use App\Support\ActedBy;
use Illuminate\Support\Facades\DB;

/**
 * What a void gives back goes to who paid it (docs/design.md PAY-5, D218): a household's invoice paid by
 * its new payer and then voided leaves its credit with the new payer, not the payer it was raised for.
 */
final class VoidCreditPayerTest extends LedgerTestCase
{
    public function test_a_households_new_payer_pays_the_line_is_voided_and_the_credit_is_theirs(): void
    {
        $family = $this->fixture->family();
        [$former, $new] = [$family['payer'], $family['adult']];
        $invoice = $this->ledgerRows->invoice($former, [2500], InvoiceLineType::MembershipTerm, forId: $family['membership']->public_id);
        $this->assertTrue(DB::transaction(fn (): mixed => $this->app->make(HouseholdRepository::class)->changePayer($family['household'], $new)));
        $payment = $this->ledgerRows->pay($invoice);
        $this->assertSame($new->id, $payment->payer_person_id);
        [$line] = $this->linesOf($invoice);

        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 2500, 'Taken back.', ActedBy::system()));

        $credit = $this->stored(Credit::class)->where('given_back_of_line_id', $line->id)->sole();
        $this->assertSame([$new->id, $payment->id], [$credit->payer_person_id, $credit->from_payment_id]);
        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame([2500, 0], [$reader->balance($new)->inCredit->amount, $reader->balance($former)->inCredit->amount]);
    }
}
