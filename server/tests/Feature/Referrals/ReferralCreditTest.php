<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Enums\Catalogue\Permission;
use App\Models\Ledger\Credit;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Ledger\LedgerTestCase;

/**
 * Credit given for a referral (docs/design.md PAY-41, REF-2, REF-4, P6, P7): the ledger gives it once for
 * its record, whatever is retried, and refuses a record that names a credit of another payer or another
 * amount; otherwise it is ordinary credit, spent and paid out as any credit is. Money, so the full set.
 */
final class ReferralCreditTest extends LedgerTestCase
{
    /** What an admin who pays credit out holds. */
    private const array ADMIN = [Permission::MoneyCreditPayoutOrderCreate, Permission::MoneyAccountView, Permission::MoneyCreditPayoutOrderConfirm, Permission::MoneyCreditPayoutOrderView, Permission::MoneyPaymentReleaseCredit, Permission::MoneyInvoiceView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    public function test_the_same_record_gives_once_and_one_that_names_another_payer_or_amount_is_refused(): void
    {
        $payer = $this->people->person();
        $record = 'referral:'.$this->unknownId()->value;

        $first = $this->ledger()->giveCredit($payer, $this->ledgerRows->money(2500), 'Referral reward', $record);
        $again = $this->ledger()->giveCredit($payer, $this->ledgerRows->money(2500), 'Referral reward', $record);

        $this->assertInstanceOf(Credit::class, $first);
        $this->assertInstanceOf(Credit::class, $again);
        $this->assertSame([$first->public_id, $record], [$again->public_id, $first->source_record]);
        $this->assertSame(1, $this->stored(Credit::class)->where('payer_person_id', $payer->id)->count(), 'Given once.');
        $this->assertSame(2500, $this->app->make(LedgerReader::class)->balance($payer)->inCredit->amount);
        foreach (['another amount' => [$payer, 2400], 'another payer' => [$this->people->person(), 2500]] as $case => [$to, $amount]) {
            try {
                $this->ledger()->giveCredit($to, $this->ledgerRows->money($amount), 'Referral reward', $record);
                $this->fail("A record that names a credit of {$case} is refused.");
            } catch (\LogicException) {
                $this->assertSame(1, $this->stored(Credit::class)->where('source_record', $record)->count(), $case);
            }
        }
        $byHand = [$this->ledger()->giveCredit($payer, $this->ledgerRows->money(100), 'Goodwill.'), $this->ledger()->giveCredit($payer, $this->ledgerRows->money(100), 'Goodwill.')];
        $this->assertSame([null, null], array_map(static fn (mixed $credit): ?string => $credit instanceof Credit ? $credit->source_record : 'refused', $byHand), 'Credit given by hand names no record, and a repeat gives again.');
        $this->assertSame(2700, $this->app->make(LedgerReader::class)->balance($payer)->inCredit->amount);
    }

    public function test_credit_given_for_a_referral_is_spent_and_paid_out_as_any_credit_is(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $payer = $this->people->person();
        $credit = $this->ledger()->giveCredit($payer, $this->ledgerRows->money(2500), 'Referral reward', 'referral:'.$this->unknownId()->value);
        $this->assertInstanceOf(Credit::class, $credit);
        $this->assertSame(1000, $this->ledger()->spendCredit($this->ledgerRows->invoice($payer, [1000])), 'It is spent as any credit is.');

        $this->order($payer, 1501, $as)->assertStatus(422)->assertJsonPath('error.code', 'notEnoughCredit')->assertJsonPath('error.fields.amount', 'At most 1500.');
        $ordered = $this->order($payer, 1500, $as)->assertStatus(201);
        $this->callOperationFromRead('POST', '/api/v1/creditPayoutOrders/'.$ordered->json('id').'/confirm', null, $as)->assertStatus(201);

        $this->assertSame(0, $this->app->make(LedgerReader::class)->balance($payer)->inCredit->amount, 'What was left of it is paid out.');
    }

    /**
     * Order a payout of a payer's credit through the operation.
     *
     * @param  Person  $payer  The payer.
     * @param  int  $amount  How much, in minor units.
     * @param  array<string, string>  $as  The caller.
     * @return TestResponse<Response>
     */
    private function order(Person $payer, int $amount, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/creditPayoutOrders', ['amount' => ['amount' => $amount, 'currency' => self::CURRENCY], 'method' => 'transfer', 'note' => null], $as);
    }
}
