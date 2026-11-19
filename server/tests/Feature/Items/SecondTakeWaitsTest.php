<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Enums\Items\ItemPriceTerm;
use App\Models\Items\Item;
use App\Models\Items\ItemPrice;
use App\Models\Items\RecurringItem;
use App\Models\Ledger\Invoice;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A second take of the same item for the same person waits for the first one's charge (docs/design.md
 * SVC-2, PAY-16): while the charge a take or an assignment ordered is not settled, a second takeItem or
 * assignItem of the same item for the same person, sent with another idempotency key, is refused as
 * `paymentUnderWay` with words to the caller, and raises no invoice, orders no charge and holds no unit.
 * Once the first charge succeeds or fails, the second is taken as any take is. Another item, another
 * person, and a take that orders no charge are never held up; the same key is answered as the first call
 * was; and a caller without the permission is refused as before.
 */
final class SecondTakeWaitsTest extends RecurringItemsTestCase
{
    private const string BUY_AGAIN = "You can't buy this again until your first payment for it has gone through.";

    /** The permissions of an admin who assigns an item that is charged, or given without charge. */
    private const array ASSIGNER = [Permission::MembersRecurringItemAssign, Permission::MoneyInvoicePay, Permission::MoneyInvoiceAdjust, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MoneyAccountView];

    public function test_each_pair_of_a_take_and_an_assignment_is_refused_while_the_first_charge_is_under_way(): void
    {
        [, $admin] = $this->signedIn(self::ASSIGNER);
        foreach ([['take', 'take'], ['take', 'assign'], ['assign', 'take'], ['assign', 'assign']] as [$first, $second]) {
            $member = $this->member();
            [, $as] = $this->signedIn(person: $member);
            $item = $this->items->item();
            $this->items->unit($item);
            $this->items->unit($item);
            $term = $this->yearly($item);
            $this->send($first, $member, $term, $as, $admin)->assertStatus(202)->assertJsonPath('charge.state', 'ordered');
            $invoices = $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count();

            $words = $second === 'take' ? self::BUY_AGAIN : "You can't give {$member->display_name} this again until their first payment for it has gone through.";
            $this->send($second, $member, $term, $as, $admin)->assertStatus(409)
                ->assertJsonPath('error.code', 'paymentUnderWay')->assertJsonPath('error.message', $words);

            $this->assertSame($invoices, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count(), "{$first} then {$second}: no invoice is raised.");
            $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count(), "{$first} then {$second}: no charge is ordered.");
            $this->assertSame(1, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->count(), "{$first} then {$second}: nothing more is held.");
            $this->assertSame(1, $this->callOperation('GET', '/api/v1/items/'.$item->public_id)->json('freeUnits'), "{$first} then {$second}: the stock is as it was.");
        }
    }

    public function test_a_second_take_of_a_price_paid_once_waits_for_the_first_charge(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $once = $this->items->term($this->items->soldOnce(once: 900), ItemPriceTerm::Once);
        $this->take($member, $once, $as)->assertStatus(202);

        $this->take($member, $once, $as)->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay')->assertJsonPath('error.message', self::BUY_AGAIN);

        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count());
        $this->assertSame(1, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count());
    }

    public function test_once_the_first_charge_has_succeeded_the_second_is_taken(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $term = $this->yearly($this->items->item(numbered: false));
        $this->take($member, $term, $as)->assertStatus(202);

        $this->work();

        $this->take($member, $term, $as)->assertStatus(202)->assertJsonPath('charge.state', 'ordered');
        $this->assertSame(2, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->whereNull('undone_at')->count(), 'The item is held twice.');
        $this->assertSame(2, $this->stored(Charge::class)->where('person_id', $member->id)->count());
    }

    public function test_once_the_first_charge_has_failed_the_second_is_the_first(): void
    {
        $member = $this->member('neverWorks');
        [, $as] = $this->signedIn(person: $member);
        $item = $this->items->item();
        $this->items->unit($item);
        $term = $this->yearly($item);
        $this->take($member, $term, $as)->assertStatus(202);

        $this->work();

        $this->assertSame(0, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->whereNull('undone_at')->count(), 'The failed take holds nothing.');
        $this->take($member, $term, $as)->assertStatus(202)->assertJsonPath('charge.state', 'ordered');
        $this->assertSame(1, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->whereNull('undone_at')->count());
        $this->assertSame(0, $this->callOperation('GET', '/api/v1/items/'.$item->public_id)->json('freeUnits'), 'The second take holds the unit.');
    }

    public function test_another_item_and_another_person_are_not_held_up(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $other = $this->member();
        [, $asOther] = $this->signedIn(person: $other);
        $term = $this->yearly($this->items->item(numbered: false));
        $this->take($member, $term, $as)->assertStatus(202);

        $this->take($member, $this->yearly($this->items->item(numbered: false)), $as)->assertStatus(202)->assertJsonPath('charge.state', 'ordered');
        $this->take($other, $term, $asOther)->assertStatus(202)->assertJsonPath('charge.state', 'ordered');

        $this->assertSame(2, $this->stored(Charge::class)->where('person_id', $member->id)->count());
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $other->id)->count());
    }

    public function test_a_take_that_orders_no_charge_is_not_held_up_and_holds_nothing_up(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        [, $admin] = $this->signedIn(self::ASSIGNER);
        $free = $this->yearly($this->items->item(yearly: 0, numbered: false));
        $this->take($member, $free, $as)->assertStatus(202)->assertJsonPath('charge', null);
        $this->take($member, $free, $as)->assertStatus(202)->assertJsonPath('charge', null);
        $term = $this->yearly($this->items->item(numbered: false));
        $this->take($member, $term, $as)->assertStatus(202)->assertJsonPath('charge.state', 'ordered');

        $this->callOperation('POST', '/api/v1/recurringItems', ['personId' => $member->public_id, 'itemPriceId' => $term->public_id, 'withoutCharge' => true, 'reason' => 'Materials for a class.'], $admin)
            ->assertStatus(202)->assertJsonPath('charge', null);

        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count());
    }

    public function test_the_same_key_sent_again_is_answered_as_the_first_call_was(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $term = $this->yearly($this->items->item(numbered: false));
        $headers = [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value];
        $path = '/api/v1/people/'.$member->public_id.'/itemTakes';
        $first = $this->callOperation('POST', $path, ['itemPriceId' => $term->public_id], $headers)->assertStatus(202);

        $this->callOperation('POST', $path, ['itemPriceId' => $term->public_id], $headers)->assertStatus(202)
            ->assertJsonPath('recurringItem.id', $first->json('recurringItem.id'))->assertJsonPath('charge.id', $first->json('charge.id'));

        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count());
    }

    public function test_a_caller_without_the_permission_is_refused_as_before(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        [, $without] = $this->signedIn([Permission::MoneyInvoicePay, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MoneyAccountView]);
        $term = $this->yearly($this->items->item(numbered: false));
        $this->take($member, $term, $as)->assertStatus(202);

        $this->callOperation('POST', '/api/v1/recurringItems', ['personId' => $member->public_id, 'itemPriceId' => $term->public_id], $without)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.recurringItem.assign');
    }

    /**
     * Take the item, or assign it, as one of the pair says.
     *
     * @param  string  $how  `take` for the member's own take, `assign` for the admin's assignment.
     * @param  Person  $member  The person it is for.
     * @param  ItemPrice  $term  The price.
     * @param  array<string, string>  $as  The member's headers.
     * @param  array<string, string>  $admin  The admin's headers.
     * @return TestResponse<Response>
     */
    private function send(string $how, Person $member, ItemPrice $term, array $as, array $admin): TestResponse
    {
        return $how === 'take'
            ? $this->take($member, $term, $as)
            : $this->callOperation('POST', '/api/v1/recurringItems', ['personId' => $member->public_id, 'itemPriceId' => $term->public_id], $admin);
    }

    /**
     * The member's own take of an item, with a fresh idempotency key.
     *
     * @param  Person  $member  The person who takes it.
     * @param  ItemPrice  $term  The price.
     * @param  array<string, string>  $as  Their headers.
     * @return TestResponse<Response>
     */
    private function take(Person $member, ItemPrice $term, array $as): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/itemTakes', ['itemPriceId' => $term->public_id], $as);
    }
}
