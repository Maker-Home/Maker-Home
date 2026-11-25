<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\Ledger\PaidLineHandler;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\RecurringItems\AssignItemRequest;
use App\Http\Requests\RecurringItems\ListRecurringItemsRequest;
use App\Http\Requests\RecurringItems\PreviewItemAssignmentRequest;
use App\Http\Requests\RecurringItems\PreviewItemTakeRequest;
use App\Http\Requests\RecurringItems\RenewRecurringItemRequest;
use App\Http\Requests\RecurringItems\TakeItemRequest;
use App\Models\Items\Item;
use App\Models\Items\ItemPrice;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Items\RecurringItemPaidLines;
use App\Services\Items\RecurringItems;
use App\Services\Ledger\PaidLineHandlers;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Payments\ChargeFollowUps;
use Database\Fixtures\ItemFixture;
use Database\Fixtures\RecurringItemFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Payments\PaymentsTestCase;
use Tests\Support\Items\ShownTotals;

/**
 * The base of the holdings part's integration and operation tests: the payments part's base, with its
 * real ledger, charger and worker, the fake payment plugin and the price quote that prices at face value,
 * and the real holdings answering which units are held; with the items and holdings fixtures.
 */
abstract class RecurringItemsTestCase extends PaymentsTestCase
{
    use ShownTotals;

    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [PagedListRequest::class, ListRecurringItemsRequest::class, PreviewItemTakeRequest::class, TakeItemRequest::class, RenewRecurringItemRequest::class, AssignItemRequest::class, PreviewItemAssignmentRequest::class];

    protected ItemFixture $items;

    protected RecurringItemFixture $holdings;

    protected InstalledPlugin $plugin;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The ledger's and the payments part's bases set every part's handler of a paid line and follow-up
        // of a charge aside; this one puts the holdings' back, the ones under test.
        foreach ([InvoiceLineType::ItemTerm, InvoiceLineType::Donation] as $type) {
            $this->app->make(PaidLineHandlers::class)->register($type, fn (): PaidLineHandler => $this->app->make(RecurringItemPaidLines::class));
        }
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::ItemTaken, function (Charge $charge): void {
            $this->app->make(RecurringItems::class)->undoFailedTakes($charge);
        });
        $this->forgetHoldings();
        $this->items = $this->app->make(ItemFixture::class);
        $this->holdings = $this->app->make(RecurringItemFixture::class);
        $this->plugin = $this->fakePlugin();
    }

    /**
     * Call an operation, as the base class does, forgetting the form request the call bound.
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
     * A member in good standing with a saved method whose charges end as a word chooses.
     *
     * @param  string  $word  How their charges end; null for no saved method.
     */
    protected function member(?string $word = 'succeeded'): Person
    {
        $person = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $person);
        if ($word !== null) {
            $this->savedFake($person, $this->plugin, $word);
        }

        return $person;
    }

    /**
     * An item's yearly term.
     *
     * @param  Item  $item  The item.
     */
    protected function yearly(Item $item): ItemPrice
    {
        return $this->items->term($item, PlanTerm::Yearly);
    }

    /**
     * The holdings' writer.
     */
    protected function writer(): RecurringItems
    {
        return $this->app->make(RecurringItems::class);
    }

    /**
     * How many hooks of one name the outbox holds about one holding.
     *
     * @param  string  $hook  The hook's name.
     * @param  string  $holdingId  The holding's public id.
     */
    protected function hooksOfHolding(string $hook, string $holdingId): int
    {
        return DB::table('hook_outbox')->where('name', $hook)->whereRaw("ids->>'recurringItemId' = ?", [$holdingId])->count();
    }

    /**
     * Forget what holds the charger, the price quote or the ledger, so each is made again with what the
     * test bound.
     */
    protected function forgetHoldings(): void
    {
        foreach ([RecurringItems::class, RecurringItemFixture::class] as $holdsCharger) {
            $this->app->forgetInstance($holdsCharger);
        }
    }
}
