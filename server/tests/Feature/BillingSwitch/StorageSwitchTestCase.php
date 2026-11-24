<?php

declare(strict_types=1);

namespace Tests\Feature\BillingSwitch;

use App\Contracts\Ledger\PaidLineHandler;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\PlanTerm;
use App\Http\Requests\BillingSwitch\SwitchRecurringItemBillerRequest;
use App\Http\Requests\RecurringItems\ListRecurringItemsRequest;
use App\Models\Items\Item;
use App\Models\Items\ItemPrice;
use App\Models\Items\ItemUnit;
use App\Models\Items\RecurringItem;
use App\Models\Items\RecurringItemPeriod;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\People\Person;
use App\Services\Items\RecurringItemPaidLines;
use App\Services\Items\RecurringItems;
use App\Services\Ledger\PaidLineHandlers;
use App\Support\Memberships\MembershipFacts;
use Database\Fixtures\ItemFixture;
use Database\Fixtures\RecurringItemFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The base of the tests of storage that comes across by a count (docs/design.md MIG-28): the billing
 * switch's base, with the holdings' own handler of a paid term put back, so a term billed here records
 * its span, and the items and holdings fixtures. A tote is an item with numbered units on a monthly
 * price. The clock is stopped by every test.
 */
abstract class StorageSwitchTestCase extends BillingSwitchTestCase
{
    /** What an admin who switches storage is given: the switch, and what the answer needs of the holder. */
    protected const array SWITCHES_STORAGE = [Permission::MoneyBillerSwitchRecordHandedOverMethods, Permission::MoneyBillerSwitchSwitchBiller, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView];

    /** A tote's price a month, in minor units. */
    protected const int MONTHLY = 3000;

    protected ItemFixture $items;

    protected RecurringItemFixture $holdings;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineType::ItemTerm, fn (): PaidLineHandler => $this->app->make(RecurringItemPaidLines::class));
        foreach ([RecurringItems::class, RecurringItemFixture::class] as $holdsCharger) {
            $this->app->forgetInstance($holdsCharger);
        }
        $this->items = $this->app->make(ItemFixture::class);
        $this->holdings = $this->app->make(RecurringItemFixture::class);
    }

    /**
     * Call an operation, forgetting the form requests of the storage switch and of the list of holdings after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ([SwitchRecurringItemBillerRequest::class, ListRecurringItemsRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A tote's monthly price, of an item with numbered units of its own.
     */
    protected function toteTerm(): ItemPrice
    {
        return $this->items->term($this->items->item(yearly: 30000, monthly: self::MONTHLY), PlanTerm::Monthly);
    }

    /**
     * A tote the store bills, brought as the count brings it: begun a month before it was last paid.
     *
     * @param  Person  $holder  Who holds it and pays.
     * @param  string  $paidThrough  The last day paid at the store, `Y-m-d`.
     * @param  ?ItemPrice  $term  Its price; a new tote's when null.
     */
    protected function broughtTote(Person $holder, string $paidThrough, ?ItemPrice $term = null): RecurringItem
    {
        $term ??= $this->toteTerm();
        $unit = $this->unitOf($term);
        $brought = $this->app->make(RecurringItems::class)->bring($holder, $term, $unit, MembershipFacts::addDays($paidThrough, -30), $paidThrough);
        $this->assertInstanceOf(RecurringItem::class, $brought);

        return $brought;
    }

    /**
     * A new unit of a price's item.
     *
     * @param  ItemPrice  $term  The price.
     */
    protected function unitOf(ItemPrice $term): ItemUnit
    {
        return $this->items->unit($this->stored(Item::class)->whereKey($term->item_id)->sole());
    }

    /**
     * Switch a holding to this system through the API, under a fresh idempotency key unless the headers carry one.
     *
     * @param  RecurringItem  $holding  The holding.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  ?string  $paidThrough  The last day the store is paid through now, `Y-m-d`; the day the count recorded when null.
     * @return TestResponse<Response>
     */
    protected function switchStorage(RecurringItem $holding, array $headers, ?string $paidThrough = null): TestResponse
    {
        $paidThrough ??= $this->recordedPaidThrough($holding);

        return $this->callOperationFromRead('POST', '/api/v1/recurringItems/'.$holding->public_id.'/switchBiller', ['billedBy' => 'here', 'paidThrough' => $paidThrough], ['Idempotency-Key' => 'storage-'.$this->ids->next()->value, ...$headers]);
    }

    /**
     * The last day a holding's spans reach, `Y-m-d`.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    protected function recordedPaidThrough(RecurringItem $holding): string
    {
        return (string) $this->stored(RecurringItemPeriod::class)->where('recurring_item_id', $holding->id)->max('ends_on');
    }

    /**
     * A holding as it is stored now.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    protected function rereadHolding(RecurringItem $holding): RecurringItem
    {
        return $this->stored(RecurringItem::class)->whereKey($holding->id)->sole();
    }

    /**
     * The terms of a holding on a payer's renewal invoices, each its first day and its amount, the oldest first.
     *
     * @param  Person  $payer  The payer.
     * @param  RecurringItem  $holding  The holding.
     * @return list<array{0: ?string, 1: int}>
     */
    protected function termsBilled(Person $payer, RecurringItem $holding): array
    {
        $invoices = array_map(static fn (Invoice $invoice): int => $invoice->id, $this->renewals($payer));

        return array_values(array_map(
            static fn (InvoiceLine $line): array => [$line->term_starts_on, $line->amount],
            $this->stored(InvoiceLine::class)->whereIn('invoice_id', $invoices)->where('type', InvoiceLineType::ItemTerm->value)->where('for_record', $holding->public_id)->orderBy('id')->get()->all(),
        ));
    }
}
