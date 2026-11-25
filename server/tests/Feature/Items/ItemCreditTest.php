<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Enums\Items\ItemTakenBy;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Items\RecurringItem;
use App\Models\Items\RecurringItemPeriod;
use App\Models\Ledger\Credit;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Credit a payer may spend comes off a take and an assignment of an item (docs/design.md PAY-32, SVC-2, SVC-3),
 * the clock stopped: the preview answers what comes off, `creditApplied`, and what the saved method is charged,
 * `amountDue`, which the take sends as `expectedTotal` and is charged; the oldest credit is spent first; a
 * credit that covers the take gives it at once with no charge; a take whose charge fails gives the credit back;
 * an admin's, a key's and a personal token's call spend it the same way. Payments, so each case has its test.
 */
final class ItemCreditTest extends RecurringItemsTestCase
{
    /** What a year of the item costs. */
    private const int YEARLY = 3650;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_a_take_spends_the_payers_credit_first_and_the_saved_method_is_charged_the_rest(): void
    {
        $member = $this->member();
        $older = $this->given($member, 300);
        $newer = $this->given($member, 500);
        [, $as] = $this->signedIn(person: $member);
        $item = $this->items->item(yearly: self::YEARLY);
        $this->items->unit($item);
        $term = $this->yearly($item);
        $preview = $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/recurringItems/previewTake', ['itemPriceId' => $term->public_id], $as)->assertStatus(200);
        $total = (int) $preview->json('total.amount');
        $this->assertGreaterThan(800, $total);
        $preview->assertJsonPath('creditApplied.amount', 800)->assertJsonPath('amountDue.amount', $total - 800);
        $headers = [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value];

        $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/recurringItems/take', ['itemPriceId' => $term->public_id, 'expectedTotal' => ['amount' => $total, 'currency' => 'USD']], [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', $total - 800);
        $this->assertSame(0, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->count(), 'A refused take writes nothing.');
        $taken = $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/recurringItems/take', $this->shownTake($member->public_id, ['itemPriceId' => $term->public_id], $headers), $headers)
            ->assertStatus(202)->assertJsonPath('charge.amount.amount', $total - 800);

        $spent = $this->stored(PaymentAllocation::class)->whereIn('credit_id', [$older->id, $newer->id])->orderBy('id')->get()->map(static fn (PaymentAllocation $row): array => [$row->credit_id, $row->amount])->all();
        $this->assertSame([[$older->id, 300], [$newer->id, 500]], $spent, 'The oldest credit first.');
        $this->assertSame(0, $this->app->make(LedgerReader::class)->spendableTotal($member));
        $this->work();
        $holding = $this->stored(RecurringItem::class)->where('public_id', $taken->json('recurringItem.id'))->sole();
        $this->assertSame(1, $this->stored(RecurringItemPeriod::class)->where('recurring_item_id', $holding->id)->count(), 'Paid in full, its span is recorded.');
    }

    public function test_credit_that_covers_a_take_gives_it_at_once_with_no_charge(): void
    {
        $member = $this->member();
        $this->given($member, 5000);
        [, $as] = $this->signedIn(person: $member);
        $item = $this->items->item(yearly: self::YEARLY);
        $this->items->unit($item);
        $term = $this->yearly($item);
        $headers = [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value];
        $body = $this->shownTake($member->public_id, ['itemPriceId' => $term->public_id], $headers);
        $this->assertSame(0, $body['expectedTotal']['amount']);

        $taken = $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/recurringItems/take', $body, $headers)->assertStatus(202)->assertJsonPath('charge', null)->assertJsonPath('recurringItem.state', 'active');

        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $member->id)->count(), 'No charge is ordered.');
        $holding = $this->stored(RecurringItem::class)->where('public_id', $taken->json('recurringItem.id'))->sole();
        $this->assertSame(1, $this->stored(RecurringItemPeriod::class)->where('recurring_item_id', $holding->id)->count(), 'Given at once.');
        $this->assertNotNull($taken->json('recurringItem.paidThrough'));
    }

    public function test_a_take_whose_charge_fails_gives_the_credit_back_to_spend(): void
    {
        $member = $this->member('neverWorks');
        $this->given($member, 800);
        $item = $this->items->item(yearly: self::YEARLY);
        $this->items->unit($item);

        $taken = $this->holdings->taken($member, $this->yearly($item));
        $this->assertSame(0, $this->app->make(LedgerReader::class)->spendableTotal($member));
        $this->work();

        $this->assertSame(PaymentsChargeState::Failed, $this->stored(Charge::class)->whereKey($taken->charge?->id)->sole()->state);
        $this->assertNotNull($this->stored(RecurringItem::class)->whereKey($taken->holding?->id)->sole()->undone_at);
        $this->assertSame(800, $this->app->make(LedgerReader::class)->spendableTotal($member), 'The credit spent comes back.');
    }

    public function test_an_admin_and_a_key_assigning_an_item_spend_the_payers_credit_and_charge_the_rest(): void
    {
        $item = $this->items->item(takenBy: ItemTakenBy::AdminsAssign, yearly: self::YEARLY);
        $this->items->unit($item);
        $this->items->unit($item);
        $assigns = [Permission::MembersRecurringItemCreate, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MoneyAccountView];
        [, $admin] = $this->signedIn($assigns);
        $made = KeysAlone::make($this->app, $this->people, $assigns);

        foreach ([$admin, KeysAlone::headers($made)] as $headers) {
            $member = $this->member();
            $this->given($member, 700);
            $response = $this->callOperation('POST', '/api/v1/recurringItems', $this->shownAssignment(['personId' => $member->public_id, 'itemPriceId' => $this->yearly($item)->public_id], [...$headers, 'Idempotency-Key' => 'assign-'.$this->unknownId()->value]), [...$headers, 'Idempotency-Key' => 'assign-'.$this->unknownId()->value])
                ->assertStatus(202)->assertJsonPath('charge.state', 'ordered');

            $charge = $this->stored(Charge::class)->where('person_id', $member->id)->sole();
            $line = $this->stored(InvoiceLine::class)->where('for_record', $response->json('recurringItem.id'))->sole();
            $this->assertSame($line->amount - 700, $charge->amount, 'The method is charged what the credit leaves.');
            $this->assertSame(0, $this->app->make(LedgerReader::class)->spendableTotal($member));
        }
    }

    public function test_a_personal_token_takes_an_item_spending_its_persons_credit(): void
    {
        $member = $this->member();
        $this->given($member, 600);
        [, $token] = $this->signedInWithPersonalToken(person: $member);
        $item = $this->items->item(yearly: self::YEARLY);
        $this->items->unit($item);
        $headers = [...$token, 'Idempotency-Key' => 'take-'.$this->unknownId()->value];
        $body = $this->shownTake($member->public_id, ['itemPriceId' => $this->yearly($item)->public_id], $headers);

        $taken = $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/recurringItems/take', $body, $headers)->assertStatus(202);

        $this->assertSame($body['expectedTotal']['amount'], $taken->json('charge.amount.amount'));
        $this->assertSame(0, $this->app->make(LedgerReader::class)->spendableTotal($member));
    }

    /**
     * Give a person credit to spend.
     *
     * @param  Person  $person  The person.
     * @param  int  $amount  How much, in minor units.
     */
    private function given(Person $person, int $amount): Credit
    {
        $credit = DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($person, $this->ledgerRows->money($amount), 'A sample credit.'));
        $this->assertInstanceOf(Credit::class, $credit);

        return $credit;
    }
}
