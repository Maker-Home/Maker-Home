<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Memberships\MembershipBiller;
use App\Models\Items\RecurringItem;
use App\Models\Ledger\InvoiceLine;
use App\Services\Billing\BillingSchedule;
use App\Services\Items\RecurringItemDues;
use App\Services\Items\RecurringItemReader;
use App\Support\Ledger\DueItem;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Tests\Support\FakeActorContext;

/**
 * A recurring item at a price taken off offer goes on at the amount it was bought at, a donation or not
 * (docs/design.md SVC-1, PAY-18): an amount is never changed in place, so a new price is a price of its
 * own, which a new buyer pays.
 */
final class ItemPriceTakenOffTest extends RecurringItemsTestCase
{
    public function test_a_tote_at_five_dollars_a_month_goes_on_at_five_through_a_billing_run_while_a_new_buyer_pays_six(): void
    {
        $item = $this->items->item(yearly: 6000, monthly: 500, numbered: false);
        $old = $this->member();
        $holding = $this->holdings->taken($old, $this->items->term($item, ItemPriceTerm::Monthly))->holding;
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $this->work();
        [, $admin] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);
        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$item->public_id, ['prices' => [['term' => 'monthly', 'price' => 600], ['term' => 'yearly', 'price' => 6000]]], $admin)->assertStatus(200);

        $next = (string) $this->app->make(RecurringItemReader::class)->view($holding)->details->nextDueOn();
        $due = array_values(array_filter($this->app->make(RecurringItemDues::class)->itemsDue($old->public_id, $next, MembershipBiller::Here), static fn (DueItem $item): bool => $item->forId === $holding->public_id));
        $this->assertSame([500], array_map(static fn (DueItem $item): int => $item->amount->amount, $due));
        $this->travelTo(CarbonImmutable::parse($next.' 12:00:00', 'UTC'));
        $run = $this->actors->actingAs(FakeActorContext::job('queuedJob:billing'), fn (): mixed => $this->app->make(BillingSchedule::class)->run($old, $next));
        $this->assertNotInstanceOf(Refusal::class, $run);
        $this->work();
        $this->assertSame([500, 500], $this->stored(InvoiceLine::class)->where('for_record', $holding->public_id)->orderBy('id')->pluck('amount')->all(), 'The billing run raises its line at the amount it was bought at.');

        $new = $this->member();
        [, $as] = $this->signedIn(person: $new);
        $price = $this->callOperation('GET', '/api/v1/items/'.$item->public_id)->assertStatus(200)->json('prices.0');
        $this->assertSame(['monthly', 600], [$price['term'], $price['price']['amount']]);
        $taken = $this->callOperation('POST', '/api/v1/people/'.$new->public_id.'/recurringItems/take', $this->shownTake($new->public_id, ['itemPriceId' => $price['id']], [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value]), [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value])->assertStatus(202);
        $this->work();
        $this->assertSame([600], $this->stored(InvoiceLine::class)->where('for_record', (string) $taken->json('recurringItem.id'))->pluck('amount')->all(), 'A new buyer pays the price offered now.');
    }
}
