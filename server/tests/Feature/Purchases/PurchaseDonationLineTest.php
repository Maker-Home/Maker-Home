<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Contracts\Ledger\PaidLineHandler;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Items\ItemTakenBy;
use App\Enums\Ledger\InvoiceLineType;
use App\Http\Requests\Pricing\QuotePriceRequest;
use App\Http\Requests\Purchases\SetPurchaseDonationRequest;
use App\Http\Requests\Purchases\StartItemPurchaseRequest;
use App\Jobs\Items\SendDonationReceipt;
use App\Models\Items\Item;
use App\Models\Ledger\InvoiceLine;
use App\Models\Purchases\Purchase;
use App\Services\Items\RecurringItemPaidLines;
use App\Services\Ledger\PaidLineHandlers;
use App\Support\RateLimits\RateLimitSettings;
use Database\Fixtures\ItemFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\SessionPurchasesTestCase;

/**
 * A donation line added to a purchase of a class seat (docs/design.md PAY-18, POR-20): it goes toward a
 * donation item anyone may give, named by its price paid once, at the amount typed where that price has
 * none; the purchase is priced again and its total grows by the gift; each refusal; the invoice carries the
 * line, whose record is the item, and its receipt follows the payment. A donation item's price is asked of
 * the price quote by that price's id.
 */
final class PurchaseDonationLineTest extends SessionPurchasesTestCase
{
    /** The form requests these tests bind besides the base's, forgotten after each call. */
    private const array FORM_REQUESTS = [SetPurchaseDonationRequest::class, StartItemPurchaseRequest::class, QuotePriceRequest::class];

    private ItemFixture $items;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([InvoiceLineType::ItemTerm, InvoiceLineType::Donation] as $type) {
            $this->app->make(PaidLineHandlers::class)->register($type, fn (): PaidLineHandler => $this->app->make(RecurringItemPaidLines::class));
        }
        $this->items = $this->app->make(ItemFixture::class);
    }

    /**
     * Call an operation, as the base class does, forgetting the form requests these tests bind.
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
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    public function test_a_donation_line_toward_a_chosen_item_is_added_to_a_seat_and_the_total_grows_by_it(): void
    {
        $session = $this->openClass(nonmember: 4000);
        $started = $this->buy($session, $this->nonmember())->assertStatus(201);
        [$id, $secret] = [(string) $started->json('purchase.id'), (string) $started->json('secret')];
        $snacks = $this->items->donation(once: null, monthly: null);
        $toward = $this->oncePrice($snacks);

        $this->donate($id, $secret, $toward, 1000)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('price.total.amount', 5000)->assertJsonCount(2, 'price.lines')
            ->assertJsonPath('price.lines.1.type', 'donation')->assertJsonPath('price.lines.1.total.amount', 1000);
        $this->donate($id, $secret, $toward, 700)->assertStatus(200)->assertJsonPath('price.total.amount', 4700)->assertJsonCount(2, 'price.lines');

        $this->pay($id, $secret);

        $purchase = $this->stored(Purchase::class)->where('public_id', $id)->sole();
        $this->assertInstanceOf(Purchase::class, $purchase);
        $lines = $this->stored(InvoiceLine::class)->where('invoice_id', $purchase->invoice_id)->orderBy('position')->get();
        $this->assertSame([InvoiceLineType::ClassSeat, InvoiceLineType::Donation], array_map(static fn (InvoiceLine $line): InvoiceLineType => $line->type, array_values($lines->all())));
        $gift = $lines[1];
        $this->assertInstanceOf(InvoiceLine::class, $gift);
        $this->assertSame($snacks->public_id, $gift->for_record, 'A gift given once is a line whose record is the item.');
        $this->assertSame(700, $gift->amount);
        $this->assertSame(1, $this->receiptsFor($gift->public_id), 'The gift\'s receipt follows the payment.');
    }

    public function test_each_refusal_of_a_donation_line(): void
    {
        // The test makes more refusals from one caller than the failure limit allows.
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicWriting), 1000);
        $session = $this->openClass();
        $started = $this->buy($session, $this->nonmember())->assertStatus(201);
        [$id, $secret] = [(string) $started->json('purchase.id'), (string) $started->json('secret')];
        $chosen = $this->items->donation(once: null, monthly: null);
        $fixed = $this->items->donation(once: 500);
        $forMembers = $this->items->donation(once: null, takenBy: ItemTakenBy::MembersInGoodStanding);
        $tote = $this->items->item(monthly: 600, numbered: false, takenBy: ItemTakenBy::Anyone);

        $this->donate($id, $secret, $this->items->term($chosen, ItemPriceTerm::Monthly)->public_id, 1000)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['itemPriceId']]]);
        $this->donate($id, $secret, $this->oncePrice($forMembers), 1000)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->donate($id, $secret, $this->items->term($tote, ItemPriceTerm::Monthly)->public_id, 1000)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->donate($id, $secret, $this->unknownId()->value, 1000)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->donate($id, $secret, $this->oncePrice($chosen), null)->assertStatus(400)->assertJsonPath('error.fields.amount', 'Needed for this donation.');
        $this->donate($id, $secret, $this->oncePrice($fixed), 900)->assertStatus(400)->assertJsonPath('error.fields.amount', 'Not for this donation.');
        $this->donate($id, $secret, $this->oncePrice($chosen), 1000, 'EUR')->assertStatus(422)->assertJsonPath('error.code', 'currencyRefused');
        $this->callOperationFromRead('PUT', '/api/v1/purchases/'.$id.'/donation', ['secret' => $secret, 'amount' => ['amount' => 500, 'currency' => self::CURRENCY]])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['itemPriceId']]]);
        $this->assertSame(4000, $this->stored(Purchase::class)->where('public_id', $id)->value('total_amount'), 'Nothing refused changed the price.');

        $this->donate($id, $secret, $this->oncePrice($fixed), null)->assertStatus(200)->assertJsonPath('price.total.amount', 4500);

        $given = $this->callOperationFromRead('POST', '/api/v1/items/'.$chosen->public_id.'/purchases', ['itemPriceId' => $this->oncePrice($chosen), 'amount' => 800, 'name' => 'Sample Giver', 'email' => 'giver-'.bin2hex(random_bytes(4)).'@example.org'])->assertStatus(201);
        $this->donate((string) $given->json('purchase.id'), (string) $given->json('secret'), $this->oncePrice($fixed), null)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    public function test_a_donation_item_s_price_is_asked_of_the_price_quote_by_its_id(): void
    {
        $chosen = $this->items->donation(once: null, monthly: null);
        $fixed = $this->items->donation(once: 500);
        $forMembers = $this->items->donation(once: 500, takenBy: ItemTakenBy::MembersInGoodStanding);

        $this->callOperationFromRead('POST', '/api/v1/quotePrice', ['type' => 'donation', 'thingId' => $this->oncePrice($chosen), 'amount' => ['amount' => 1200, 'currency' => self::CURRENCY]])->assertStatus(200)
            ->assertJsonPath('total.amount', 1200)->assertJsonPath('lines.0.type', 'donation');
        $this->callOperationFromRead('POST', '/api/v1/quotePrice', ['type' => 'donation', 'thingId' => $this->items->term($chosen, ItemPriceTerm::Monthly)->public_id, 'amount' => ['amount' => 2500, 'currency' => self::CURRENCY]])->assertStatus(200)
            ->assertJsonPath('total.amount', 2500);
        $this->callOperationFromRead('POST', '/api/v1/quotePrice', ['type' => 'donation', 'thingId' => $this->oncePrice($fixed)])->assertStatus(200)->assertJsonPath('total.amount', 500);
        $this->callOperationFromRead('POST', '/api/v1/quotePrice', ['type' => 'donation', 'thingId' => $this->oncePrice($fixed), 'amount' => ['amount' => 900, 'currency' => self::CURRENCY]])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('POST', '/api/v1/quotePrice', ['type' => 'donation', 'thingId' => $this->oncePrice($chosen)])->assertStatus(422);
        $this->callOperationFromRead('POST', '/api/v1/quotePrice', ['type' => 'donation', 'thingId' => $this->oncePrice($forMembers)])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
    }

    /**
     * Add a donation to a purchase through the operation.
     *
     * @param  string  $purchaseId  The purchase.
     * @param  string  $secret  Its secret.
     * @param  string  $itemPriceId  The price the gift goes toward.
     * @param  ?int  $amount  The amount typed; null for none.
     * @param  string  $currency  Its currency.
     * @return TestResponse<Response>
     */
    private function donate(string $purchaseId, string $secret, string $itemPriceId, ?int $amount, string $currency = self::CURRENCY): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/purchases/'.$purchaseId.'/donation', [
            'secret' => $secret,
            'itemPriceId' => $itemPriceId,
            ...($amount === null ? [] : ['amount' => ['amount' => $amount, 'currency' => $currency]]),
        ]);
    }

    /**
     * The public id of an item's price paid once.
     *
     * @param  Item  $item  The item.
     */
    private function oncePrice(Item $item): string
    {
        return $this->items->term($item, ItemPriceTerm::Once)->public_id;
    }

    /**
     * How many receipts of a donation are on the job queue for one line.
     *
     * @param  string  $lineId  The line's public id.
     */
    private function receiptsFor(string $lineId): int
    {
        $found = 0;
        foreach (DB::table('jobs')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendDonationReceipt::class]]) : null;
            if ($job instanceof SendDonationReceipt && $job->lineId === $lineId) {
                $found++;
            }
        }

        return $found;
    }
}
