<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Integrations\PaymentStatus;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Checkouts\Checkout;
use App\Models\Ledger\Credit;
use App\Models\Payments\Charge;
use App\Models\Pricing\DiscountCode;
use App\Models\Sessions\Session;
use App\Services\Ledger\Ledger;
use App\Services\Pricing\DiscountCodes;
use App\Services\Pricing\PricingQuotes;
use App\Services\Pricing\TaxTable;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Database\Fixtures\PricingFixture;
use Illuminate\Support\Facades\DB;

/**
 * listSessionPurchases reads its rows' records once for the page (EVT-6): each row of a page is the row it is read
 * alone, in every state the list shows.
 */
final class SessionPurchaseListRowsTest extends SessionPurchasesTestCase
{
    /** What an admin listing a session's purchases holds. */
    private const array LIST_PERMISSIONS = [Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::EventsRosterView];

    private PricingFixture $pricing;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->pricing = $this->app->make(PricingFixture::class);
        // The price quote of the server, so a code that stopped holding is priced again as paying would price it.
        $this->swap(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        // The totals here are untaxed, and the table of which class each type of line is in is shared by the run.
        $table = $this->app->make(TaxTable::class);
        foreach (InvoiceLineType::cases() as $type) {
            $this->assertNotInstanceOf(Refusal::class, $table->putTypeInClass($type, null, null));
        }
    }

    public function test_each_row_of_a_page_in_every_state_is_the_row_read_alone(): void
    {
        $session = $this->openClass(seats: 10);
        $refunded = $this->unfulfilled($session);
        $heldAsCredit = $this->unfulfilled($session, 'neverWorks');
        $this->work();
        $canceled = $this->buy($session, $this->nonmember())->assertStatus(201);
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$canceled->json('purchase.id').'/cancel', ['secret' => (string) $canceled->json('secret')])->assertStatus(200);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $this->assertInstanceOf(Credit::class, DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($member, new Money(1000, self::CURRENCY), 'A sample credit.')));
        $completed = $this->buy($session, [], $as)->assertStatus(201);
        $this->pay((string) $completed->json('purchase.id'), (string) $completed->json('secret'), headers: $as);
        $holding = $this->forChild($session, $this->pricing->shareCode());
        $ending = $this->pricing->shareCode();
        $stopped = $this->forChild($session, $ending);
        $this->app->make(DiscountCodes::class)->end($ending);
        [, $admin] = $this->signedIn(self::LIST_PERMISSIONS);
        $list = '/api/v1/sessions/'.$session->public_id.'/purchases?';

        $given = [];
        foreach (['open' => 2, 'completed' => 1, 'canceled' => 1, 'unfulfilled' => 2] as $state => $count) {
            $whole = (array) $this->callOperation('GET', $list.'state='.$state.'&limit=20', headers: $admin)->assertStatus(200)->json('items');
            $this->assertCount($count, $whole, "The {$state} purchases.");
            $walked = [];
            $path = $list.'state='.$state.'&limit=1';
            for ($pages = 0; $pages < $count; $pages++) {
                $one = $this->callOperation('GET', $path, headers: $admin)->assertStatus(200);
                $walked = [...$walked, ...(array) $one->json('items')];
                $path = $list.'state='.$state.'&limit=1&cursor='.urlencode((string) $one->json('nextCursor'));
            }
            $this->assertSame($walked, $whole, "Each {$state} purchase is the same in a page as alone.");
            $given[$state] = $whole;
        }

        $this->assertSame([$stopped, $holding], array_column($given['open'], 'id'));
        $this->assertSame([false, true], array_column($given['open'], 'discountCodeApplied'));
        $this->assertSame([$completed->json('purchase.id'), 1000], [$given['completed'][0]['id'], $given['completed'][0]['creditApplied']['amount']]);
        $this->assertSame($canceled->json('purchase.id'), $given['canceled'][0]['id']);
        $this->assertSame([$heldAsCredit, $refunded], array_column($given['unfulfilled'], 'id'));
        $this->assertSame(['heldAsCredit', 'refunded'], array_column(array_column($given['unfulfilled'], 'refund'), 'state'));
    }

    /**
     * A guardian's purchase of a seat for their child, a buyer of its own, with a code applied.
     *
     * @param  Session  $session  The session.
     * @param  DiscountCode  $code  The code.
     * @return string The purchase's id.
     */
    private function forChild(Session $session, DiscountCode $code): string
    {
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor();
        [, $as] = $this->signedIn(person: $guardian);
        $started = $this->buy($session, ['attends' => false, 'attendeeIds' => [$child->public_id]], $as)->assertStatus(201);
        $id = (string) $started->json('purchase.id');
        $this->callOperationFromRead('PUT', '/api/v1/purchases/'.$id.'/discountCode', ['secret' => (string) $started->json('secret'), 'code' => $code->code])
            ->assertStatus(200)->assertJsonPath('discountCodeApplied', true);

        return $id;
    }

    /**
     * A visitor's seat whose declined charge the company later took, settled by hand after the purchase ran out, so
     * no seat is given and its payment is refunded, the refund ending as the word says once worked.
     *
     * @param  Session  $session  The session.
     * @param  string  $refunds  How the refund ends: `succeeded` or a failure's reason.
     * @return string The purchase's id.
     */
    private function unfulfilled(Session $session, string $refunds = 'succeeded'): string
    {
        $bought = $this->buy($session, $this->nonmember())->assertStatus(201);
        $id = (string) $bought->json('purchase.id');
        [$checkoutId] = $this->pay($id, (string) $bought->json('secret'), 'neverWorks');
        $charge = $this->stored(Charge::class)->where('public_id', $this->stored(Checkout::class)->where('public_id', $checkoutId)->sole()->charge_reference)->sole();
        $this->travelTo($this->purchase($id)->expires_at->addSecond());
        $held = $this->provider->charges[$charge->public_id];
        $this->provider->charges[$charge->public_id] = new PaymentCharge($charge->public_id, 'fake-ch-'.$charge->public_id, PaymentStatus::Succeeded, null, $held->amount, now()->toDateTimeImmutable());
        $this->provider->refundsEnd[$charge->public_id] = $refunds;
        DB::transaction(function () use ($charge): void {
            $this->app->make(PaymentReports::class)->record($this->plugin, new PaymentReport(PaymentReportType::Charge, 'fake-ch-'.$charge->public_id, now()->subMinute()->toDateTimeImmutable(), $charge->public_id, null, PaymentStatus::Succeeded, null));
        });
        [, $settler] = $this->signedIn([Permission::MoneyChargeSettle, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MoneyAccountView]);
        $this->reauthentications->given = true;
        $this->callOperationFromRead('POST', '/api/v1/charges/'.$charge->public_id.'/settle', ['outcome' => 'taken', 'providerReference' => 'fake-ch-'.$charge->public_id, 'takenOn' => $this->ledgerRows->day(0)], [...$settler, 'Idempotency-Key' => 'hand-'.self::idempotencyKey()])
            ->assertStatus(200)->assertJsonPath('state', 'succeeded');

        return $id;
    }
}
