<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Items\ItemTakenBy;
use App\Models\Items\Item;
use App\Models\Items\RecurringItem;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Support\Api\StandardRefusals;
use App\Support\Items\ItemTake;
use App\Support\Refusal;
use Database\Fixtures\RecurringItemFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The preview of an assignment, `previewItemAssignment`, and the amount the assignment is sent
 * (docs/design.md SVC-2, PAY-16, PAY-32), the clock stopped: the preview answers the days, the price, the
 * payer's credit that comes off and what the saved method would be charged, or zeros for one given without
 * charge, and writes nothing; it asks what the assignment asks and refuses what it refuses; `assignItem`
 * sends `expectedTotal`, required, is charged exactly that amount, and is refused `priceChanged` with the
 * new total and nothing written where what it would charge is not that amount, a price changed between the
 * preview and the press among them; a key previews and assigns. Payments, so each case has its test.
 */
final class ItemAssignmentPreviewTest extends IncludedUnitsTestCase
{
    /** What a year of the item costs. */
    private const int YEARLY = 3650;

    /** What an admin who assigns and charges holds. */
    private const array ASSIGNER = [Permission::MembersRecurringItemCreate, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MoneyAccountView];

    /** The path of the preview. */
    private const string PREVIEW = '/api/v1/recurringItems/preview';

    /** The path of the assignment. */
    private const string ASSIGN = '/api/v1/recurringItems';

    public function test_the_preview_answers_the_price_the_credit_and_what_is_due_and_zeros_without_charge(): void
    {
        $member = $this->member();
        $this->credit($member, 700);
        $item = $this->unitItem();
        [, $as] = $this->signedIn([...self::ASSIGNER, Permission::MoneyInvoiceAdjustmentCreate]);
        $body = ['personId' => $member->public_id, 'itemPriceId' => $this->yearly($item)->public_id];

        $charged = $this->callOperation('POST', self::PREVIEW, $body, $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');

        $this->assertSame(['startsOn', 'endsOn', 'priceBeforeTax', 'tax', 'total', 'charges', 'freeUnits', 'includedWith', 'creditApplied', 'amountDue'], array_keys((array) $charged->json()));
        $total = (int) $charged->json('total.amount');
        $this->assertGreaterThan(700, $total);
        $charged->assertJsonPath('startsOn', $this->fixture->day(0))->assertJsonPath('charges', true)->assertJsonPath('freeUnits', 1)
            ->assertJsonPath('creditApplied.amount', 700)->assertJsonPath('amountDue.amount', $total - 700)->assertJsonPath('amountDue.currency', 'USD');

        $free = $this->callOperation('POST', self::PREVIEW, [...$body, 'withoutCharge' => true], $as)->assertStatus(200);

        $free->assertJsonPath('charges', false)->assertJsonPath('startsOn', $charged->json('startsOn'))->assertJsonPath('endsOn', $charged->json('endsOn'));
        foreach (['priceBeforeTax', 'tax', 'total', 'creditApplied', 'amountDue'] as $field) {
            $this->assertSame(0, $free->json($field.'.amount'), $field.' is nothing without charge.');
        }
    }

    public function test_the_preview_writes_nothing(): void
    {
        $member = $this->member();
        $item = $this->unitItem();
        [, $as] = $this->signedIn(self::ASSIGNER);
        $entries = $this->auditEntries();
        $charges = $this->stored(Charge::class)->count();

        $this->callOperation('POST', self::PREVIEW, ['personId' => $member->public_id, 'itemPriceId' => $this->yearly($item)->public_id], $as)->assertStatus(200);

        $this->assertSame($entries, $this->auditEntries(), 'No record is written.');
        $this->assertSame(0, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->count(), 'Nothing is assigned.');
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count(), 'Nothing is raised.');
        $this->assertSame($charges, $this->stored(Charge::class)->count(), 'Nothing is charged.');
        $this->assertSame(1, $this->callOperation('GET', '/api/v1/items/'.$item->public_id)->json('freeUnits'), 'No unit is held.');
    }

    public function test_the_preview_refuses_what_the_assignment_refuses(): void
    {
        $member = $this->member();
        $term = $this->yearly($this->unitItem());
        $body = ['personId' => $member->public_id, 'itemPriceId' => $term->public_id];
        $free = [...$body, 'withoutCharge' => true];
        [, $without] = $this->signedIn(array_values(array_filter(self::ASSIGNER, static fn (Permission $permission): bool => $permission !== Permission::MembersRecurringItemCreate)));
        [, $notCharging] = $this->signedIn(array_values(array_filter(self::ASSIGNER, static fn (Permission $permission): bool => $permission !== Permission::MoneyInvoicePay)));
        [$admin, $notWaiving] = $this->signedIn(self::ASSIGNER);
        $narrowed = $this->callers->withPersonalToken($admin, [TokenScope::MembersChange])['headers'];

        $this->assertBothRefused($body, $without, 403, 'permissionMissing', 'members.recurringItem.create');
        $this->assertBothRefused($body, $notCharging, 403, 'permissionMissing', 'money.invoice.pay');
        $this->assertBothRefused([...$free, 'reason' => 'Materials for a class.'], $notWaiving, 403, 'permissionMissing', 'money.invoiceAdjustment.create');
        $this->assertBothRefused($body, $narrowed, 403, 'scopeExcludes');
        $this->assertBothRefused(['personId' => $member->public_id, 'itemPriceId' => $this->unknownId()->value], $notWaiving, 422, 'unknownReference');
        $this->callOperation('POST', self::PREVIEW, [...$body, 'reason' => 'No.'], $notWaiving)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->assertSame(0, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->count());
    }

    public function test_a_person_the_caller_may_not_be_given_is_an_unknown_reference_as_one_not_on_file(): void
    {
        $member = $this->member();
        $term = $this->yearly($this->items->item(numbered: false));
        $blind = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MembersRecurringItemCreate]));

        $hidden = $this->callOperation('POST', self::PREVIEW, ['personId' => $member->public_id, 'itemPriceId' => $term->public_id], $blind)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $unknown = $this->callOperation('POST', self::PREVIEW, ['personId' => $this->unknownId()->value, 'itemPriceId' => $term->public_id], $blind)->assertStatus(422);

        $this->assertSame($unknown->json('error'), $hidden->json('error'));
    }

    public function test_an_assignment_sent_the_previews_amount_assigns_and_charges_that_amount(): void
    {
        $member = $this->member();
        $this->credit($member, 700);
        $item = $this->unitItem();
        [, $as] = $this->signedIn(self::ASSIGNER);
        $body = $this->shownAssignment(['personId' => $member->public_id, 'itemPriceId' => $this->yearly($item)->public_id], $as);
        $this->assertGreaterThan(0, $body['expectedTotal']['amount']);

        $this->assign($body, $as)->assertStatus(202)->assertJsonPath('charge.state', 'ordered')->assertJsonPath('charge.amount.amount', $body['expectedTotal']['amount']);

        $this->assertSame($body['expectedTotal']['amount'], $this->stored(Charge::class)->where('person_id', $member->id)->sole()->amount);
    }

    public function test_another_amount_or_currency_is_refused_with_the_total_and_nothing_is_written(): void
    {
        $member = $this->member();
        $item = $this->unitItem();
        [, $as] = $this->signedIn(self::ASSIGNER);
        $body = $this->shownAssignment(['personId' => $member->public_id, 'itemPriceId' => $this->yearly($item)->public_id], $as);
        $due = $body['expectedTotal']['amount'];

        $this->assertPriceChanged($this->assign([...$body, 'expectedTotal' => ['amount' => $due + 1, 'currency' => 'USD']], $as), $member, $item, $due);
        $this->assertPriceChanged($this->assign([...$body, 'expectedTotal' => ['amount' => $due, 'currency' => 'EUR']], $as), $member, $item, $due);
        $this->assertPriceChanged($this->assign([...$body, 'expectedTotal' => ['amount' => 0, 'currency' => 'USD']], $as), $member, $item, $due);
    }

    public function test_an_assignment_without_the_amount_shown_is_malformed(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(self::ASSIGNER);

        $this->assign(['personId' => $member->public_id, 'itemPriceId' => $this->yearly($this->unitItem())->public_id], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['expectedTotal']]]);
        $this->assertSame(0, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->count());
    }

    public function test_without_charge_0_passes_in_any_currency_and_any_other_amount_is_refused(): void
    {
        $member = $this->member();
        $item = $this->unitItem();
        [, $as] = $this->signedIn([...self::ASSIGNER, Permission::MoneyInvoiceAdjustmentCreate]);
        $body = $this->shownAssignment(['personId' => $member->public_id, 'itemPriceId' => $this->yearly($item)->public_id, 'withoutCharge' => true, 'reason' => 'Materials for a class.'], $as);
        $this->assertSame(0, $body['expectedTotal']['amount']);

        $this->assertPriceChanged($this->assign([...$body, 'expectedTotal' => ['amount' => 1, 'currency' => 'USD']], $as), $member, $item, 0);

        $this->assign([...$body, 'expectedTotal' => ['amount' => 0, 'currency' => 'EUR']], $as)->assertStatus(202)->assertJsonPath('charge', null)->assertJsonPath('recurringItem.assignedWithoutCharge', true);
    }

    public function test_a_price_changed_between_the_preview_and_the_press_is_refused_and_the_new_preview_is_charged(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 1);
        [$member] = $this->onPlan($plan);
        [, $as] = $this->signedIn(self::ASSIGNER);
        $request = ['personId' => $member->public_id, 'itemPriceId' => $this->yearly($item)->public_id];
        $body = $this->shownAssignment($request, $as);
        $this->assertSame(0, $body['expectedTotal']['amount'], 'The preview gives it free, included with the plan.');

        $this->setIncluded($item, []);
        $after = $this->shownAssignment($request, $as);
        $this->assertGreaterThan(0, $after['expectedTotal']['amount']);
        $this->assertPriceChanged($this->assign($body, $as), $member, $item, $after['expectedTotal']['amount']);

        $this->credit($member, 500);
        $this->assertPriceChanged($this->assign($after, $as), $member, $item, $after['expectedTotal']['amount'] - 500);

        $last = $this->shownAssignment($request, $as);
        $this->assign($last, $as)->assertStatus(202)->assertJsonPath('charge.amount.amount', $last['expectedTotal']['amount']);
    }

    public function test_an_assignment_shown_included_that_comes_to_charge_under_the_lock_asks_who_acts_and_spends_no_credit(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 1);
        [$member] = $this->onPlan($plan);
        $this->credit($member, 10000);
        $term = $this->yearly($item);
        $shown = RecurringItemFixture::shown($this->writer(), $member, $term, true);
        $this->assertSame(0, $shown->amount, 'Shown free, included with the plan.');
        $this->setIncluded($item, []);
        $asked = [];
        $notToCharge = static function (Person $payer) use (&$asked): Refusal {
            $asked[] = $payer->id;

            return StandardRefusals::permissionMissing(Permission::MoneyInvoicePay);
        };

        $taken = $this->writer()->take(new ItemTake($member, $term, $this->people->person(), $shown, true, notToCharge: $notToCharge));

        $this->assertInstanceOf(Refusal::class, $taken);
        $this->assertSame('permissionMissing', $taken->code->value, 'Priced to charge under the lock, it asks who acts before the credit pays it.');
        $this->assertSame([$member->id], $asked);
        $this->assertSame(0, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->count(), 'Nothing is assigned.');
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count(), 'Nothing is raised.');
        $this->assertSame(10000, $this->app->make(LedgerReader::class)->spendableTotal($member), 'No credit is spent.');
    }

    public function test_a_key_previews_and_assigns(): void
    {
        $member = $this->member();
        $item = $this->items->item(takenBy: ItemTakenBy::AdminsAssign, yearly: self::YEARLY);
        $this->items->unit($item);
        $made = KeysAlone::make($this->app, $this->people, self::ASSIGNER);
        $headers = KeysAlone::headers($made);
        $body = $this->shownAssignment(['personId' => $member->public_id, 'itemPriceId' => $this->yearly($item)->public_id], $headers);
        $this->assertGreaterThan(0, $body['expectedTotal']['amount']);

        $this->assign($body, $headers)->assertStatus(202)->assertJsonPath('charge.amount.amount', $body['expectedTotal']['amount']);

        $this->assertSame($made->key->id, $this->stored(Charge::class)->where('person_id', $member->id)->sole()->ordered_by_integration_key_id);
    }

    /**
     * Hold the preview and the assignment to the same refusal for the same caller and request, with nothing assigned.
     *
     * @param  array<string, mixed>  $body  The assignment's request, without the amount shown.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  int  $status  The status both answer.
     * @param  string  $code  The refusal's code.
     * @param  ?string  $permission  The permission the refusal names, where it names one.
     */
    private function assertBothRefused(array $body, array $headers, int $status, string $code, ?string $permission = null): void
    {
        $preview = $this->callOperation('POST', self::PREVIEW, array_diff_key($body, ['reason' => true]), $headers)->assertStatus($status)->assertJsonPath('error.code', $code);
        $act = $this->assign([...$body, 'expectedTotal' => ['amount' => 0, 'currency' => 'USD']], $headers)->assertStatus($status)->assertJsonPath('error.code', $code);
        if ($permission !== null) {
            $preview->assertJsonPath('error.permission', $permission);
            $act->assertJsonPath('error.permission', $permission);
        }
    }

    /**
     * Hold an assignment refused `priceChanged` with what it would charge, in the words of every such
     * refusal, with nothing assigned, no unit held, no invoice raised and nothing charged.
     *
     * @param  TestResponse<Response>  $response  The assignment's answer.
     * @param  Person  $member  Who it was for, and pays.
     * @param  Item  $item  The item.
     * @param  int  $total  What it would charge, in minor units.
     */
    private function assertPriceChanged(TestResponse $response, Person $member, Item $item, int $total): void
    {
        $response->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total', ['amount' => $total, 'currency' => 'USD'])
            ->assertJsonPath('error.message', 'This costs $'.number_format($total / 100, 2).'. Check the amount and try again.');
        $this->assertSame(0, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->count(), 'Nothing is assigned.');
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count(), 'Nothing is raised.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $member->id)->count(), 'Nothing is charged.');
        $this->assertGreaterThan(0, $this->callOperation('GET', '/api/v1/items/'.$item->public_id)->json('freeUnits'), 'No unit is held.');
    }

    /**
     * Assign through the operation, with a fresh idempotency key.
     *
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function assign(array $body, array $headers): TestResponse
    {
        return $this->callOperation('POST', self::ASSIGN, $body, [...$headers, 'Idempotency-Key' => 'assign-'.$this->unknownId()->value]);
    }

    /**
     * An item by the year with one numbered unit.
     */
    private function unitItem(): Item
    {
        $item = $this->items->item(yearly: self::YEARLY);
        $this->items->unit($item);

        return $item;
    }

    /**
     * Give a person credit through the ledger.
     *
     * @param  Person  $person  Who.
     * @param  int  $amount  The credit, in minor units.
     */
    private function credit(Person $person, int $amount): void
    {
        $credit = DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($person, $this->ledgerRows->money($amount), 'A sample credit.'));
        $this->assertInstanceOf(Credit::class, $credit);
    }
}
