<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\HookAnnouncer;
use App\Contracts\Ledger\PaidLineHandler;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Ledger\InvoiceLineType;
use App\Http\Requests\Purchases\SetPurchaseDonationRequest;
use App\Http\Requests\Purchases\StartItemPurchaseRequest;
use App\Http\Requests\Purchases\StartPurchaseCheckoutRequest;
use App\Jobs\Items\SendDonationReceipt;
use App\Models\Items\Item;
use App\Models\Purchases\Purchase;
use App\Services\Items\DonationReceipts;
use App\Services\Items\RecurringItemPaidLines;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\PaidLineHandlers;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\NotificationTarget;
use App\Support\System\SystemSettings;
use Database\Fixtures\ItemFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Checkouts\CheckoutsTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Items\ShownTotals;
use Tests\Support\Purchases\ShownPurchaseTotal;

/**
 * The base of the tests of an item bought with a card entered (docs/design.md POR-20, PAY-18), on the
 * checkouts part's: real checkouts, charges, the ledger and the charge's worker over the fake payment
 * plugin, the price quote that prices at face value, and the real handler of a paid line of an item, so a
 * purchase paid ends as a paid line, or as a recurring item with its first span and a saved card.
 */
abstract class ItemPurchasesTestCase extends CheckoutsTestCase
{
    use ShownTotals;

    /** The frontend's address the links open. */
    protected const string FRONTEND = 'https://front.example.org';

    /** The form requests a purchase calls, forgotten after each call. */
    private const array FORM_REQUESTS = [StartItemPurchaseRequest::class, StartPurchaseCheckoutRequest::class, SetPurchaseDonationRequest::class];

    protected ItemFixture $items;

    protected InstalledPlugin $plugin;

    /** The last job on the queue before the test began, so a test runs only its own. */
    private int $jobsBefore = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(HookAnnouncer::class, $this->hooks);
        $this->app->forgetInstance(Ledger::class);
        // The ledger's base sets every part's handler of a paid line aside; this one puts the items' back.
        foreach ([InvoiceLineType::ItemTerm, InvoiceLineType::Donation] as $type) {
            $this->app->make(PaidLineHandlers::class)->register($type, fn (): PaidLineHandler => $this->app->make(RecurringItemPaidLines::class));
        }
        $this->settings->set(SystemSettings::FRONTEND_ADDRESS, self::FRONTEND);
        $this->items = $this->app->make(ItemFixture::class);
        $this->plugin = $this->fakePlugin();
        $this->jobsBefore = (int) DB::table('jobs')->max('id');
    }

    /**
     * Call an operation, forgetting the form requests a purchase calls after it.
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

    /**
     * What a visitor types, with an address of the test's own.
     *
     * @param  array<string, mixed>  $more  Fields to add or replace.
     * @return array<string, mixed>
     */
    protected function visitor(array $more = []): array
    {
        return ['name' => 'Sample Giver', 'email' => 'giver-'.bin2hex(random_bytes(6)).'@example.org', ...$more];
    }

    /**
     * Start to buy an item through the operation.
     *
     * @param  Item  $item  The item.
     * @param  array<string, mixed>  $body  What is sent.
     * @param  array<string, string>  $headers  Who calls.
     * @return TestResponse<Response>
     */
    protected function buy(Item $item, array $body, array $headers = []): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/items/'.$item->public_id.'/purchases', $body, $headers);
    }

    /**
     * The id of an item's price of a term, as a purchase names it.
     *
     * @param  Item  $item  The item.
     * @param  ItemPriceTerm  $term  The term.
     */
    protected function priceId(Item $item, ItemPriceTerm $term): string
    {
        return $this->items->term($item, $term)->public_id;
    }

    /**
     * Start to buy an item and expect a purchase: its id and its secret.
     *
     * @param  Item  $item  The item.
     * @param  array<string, mixed>  $body  What is sent.
     * @param  array<string, string>  $headers  Who calls.
     * @return array{0: string, 1: string}
     */
    protected function bought(Item $item, array $body, array $headers = []): array
    {
        $started = $this->buy($item, $body, $headers)->assertStatus(201);

        return [(string) $started->json('purchase.id'), (string) $started->json('secret')];
    }

    /**
     * Pay a purchase, as the payer's browser does, and work the charge.
     *
     * @param  string  $purchaseId  The purchase.
     * @param  string  $secret  Its secret.
     * @param  string  $outcome  The outcome the fake's entry chooses.
     */
    protected function payFor(string $purchaseId, string $secret, string $outcome = 'succeeded'): void
    {
        $begun = $this->callOperation('POST', '/api/v1/purchases/'.$purchaseId.'/checkouts', ['secret' => $secret, 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $purchaseId)], ['Idempotency-Key' => 'pay-'.bin2hex(random_bytes(6))])->assertStatus(201);
        $this->complete((string) $begun->json('checkout.id'), (string) $begun->json('secret'), $outcome)->assertStatus(202);
        $this->work();
    }

    /**
     * The purchase as stored now.
     *
     * @param  string  $purchaseId  Its public id.
     */
    protected function purchase(string $purchaseId): Purchase
    {
        $purchase = $this->stored(Purchase::class)->where('public_id', $purchaseId)->sole();
        $this->assertInstanceOf(Purchase::class, $purchase);

        return $purchase;
    }

    /**
     * Run each receipt of a donation on the job queue, as the worker would, and answer what it sent.
     *
     * @return list<NotificationTarget>
     */
    protected function runReceipts(): array
    {
        $before = count($this->notifier->sent);
        foreach (DB::table('jobs')->where('id', '>', $this->jobsBefore)->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendDonationReceipt::class]]) : null;
            if ($job instanceof SendDonationReceipt) {
                $this->actors->actingAs(FakeActorContext::job('queuedJob:sendDonationReceipt'), function () use ($job): bool {
                    $job->handle($this->app->make(DonationReceipts::class));

                    return true;
                });
                DB::table('jobs')->where('id', $row->id)->delete();
            }
        }

        return array_values(array_map(static fn (array $sent): NotificationTarget => $sent['target'], array_filter(array_slice($this->notifier->sent, $before), static fn (array $sent): bool => $sent['key'] === DonationReceipts::RECEIVED)));
    }

    /**
     * The headers of the token a link's secret is exchanged for, through the operation.
     *
     * @param  string  $secret  The secret.
     * @return array<string, string>
     */
    protected function exchanged(string $secret): array
    {
        $response = $this->callOperation('POST', '/api/v1/linkExchanges', ['secret' => $secret])->assertStatus(201);

        return ['Authorization' => 'Bearer '.$response->json('token')];
    }
}
