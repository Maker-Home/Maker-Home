<?php

declare(strict_types=1);

namespace Providers\Square\Tests;

use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentOutsidePage;
use App\Contracts\Capabilities\PaymentOutsidePayment;
use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentSettlementPage;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;
use Providers\Square\SquareProvider;
use Providers\Square\SquareTerms;

/**
 * What the Square provider reads over a period (docs/design.md PAY-51, PAY-61, PAY-62): the payments
 * taken at the seller's register, each with the tax its order collected, its location's name and its
 * customer where there is one, a payment the member system started there marked with the system's own
 * reference so it is never read in twice; and what Square paid out, with the fees it kept.
 */
final class SquareReadingTest extends TestCase
{
    /** The provider's world, fresh for each test. */
    private SquareHarness $harness;

    /**
     * A fresh world.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new SquareHarness;
    }

    /**
     * A register sale is read in with its tax and its customer and a payment it started is marked as its own.
     */
    public function test_a_register_sale_is_read_in_with_its_tax_and_its_customer_and_a_payment_it_started_is_marked_as_its_own(): void
    {
        $sale = $this->harness->square->registerSale(2140, 140, 'CUSTSTOREBUYER', 'buyer@example.org');
        $walkIn = $this->harness->square->registerSale(500, 35);
        $own = $this->charge('dues-'.bin2hex(random_bytes(8)), 4500);
        $this->charge('dues-'.str_repeat('z', 50).bin2hex(random_bytes(8)), 3000);
        $this->harness->clock->advance(60);
        $period = new PaymentPeriodRequest(new \DateTimeImmutable('@'.(SquareHarness::START - 3600)), new \DateTimeImmutable('@'.(SquareHarness::START + 3600)));
        $provider = $this->harness->provider();

        $store = $provider->readOutsidePayments($period);
        $this->assertInstanceOf(PaymentOutsidePage::class, $store);
        $online = $provider->readOutsidePayments(new PaymentPeriodRequest($period->from, $period->until, new PaymentPageRequest($store->nextCursor)));

        $this->assertInstanceOf(PaymentOutsidePage::class, $online);
        $this->assertNull($online->nextCursor, 'The second of the two locations is the last.');
        $this->assertSame([$sale, $walkIn], array_map(static fn (PaymentOutsidePayment $payment): string => $payment->providerReference, $store->payments));
        [$first, $second] = $store->payments;
        $this->assertSame([2140, 140, 'Store', 'buyer@example.org', 'CUSTSTOREBUYER', null], [$first->amount->amount, $first->tax?->amount, $first->place, $first->payerAddress, $first->providerCustomerReference, $first->reference]);
        $this->assertSame([35, null, null, null], [$second->tax?->amount, $second->payerAddress, $second->providerCustomerReference, $second->reference], 'A sale with no customer belongs to nobody.');
        $this->assertCount(1, $online->payments, 'A payment of its own whose reference Square kept only as its digest is left out, since it cannot be marked as its own.');
        $this->assertSame([$own[1], $own[0], 'Online'], [$online->payments[0]->providerReference, $online->payments[0]->reference, $online->payments[0]->place], 'A payment the member system started carries its reference, so it is not read in again.');
    }

    /**
     * A failed payment is not read in and a cursor it did not give is refused.
     */
    public function test_a_failed_payment_is_not_read_in_and_a_cursor_it_did_not_give_is_refused(): void
    {
        $provider = $this->harness->provider(['registerLocationIds' => null]);
        $provider->completeCheckout($this->checkoutCompletion($provider, 'declined-'.bin2hex(random_bytes(8)), 900, 'cnon:tryAgainLater-'.bin2hex(random_bytes(4))));
        $this->harness->clock->advance(60);
        $from = new \DateTimeImmutable('@'.(SquareHarness::START - 3600));
        $until = new \DateTimeImmutable('@'.(SquareHarness::START + 3600));

        $page = $provider->readOutsidePayments(new PaymentPeriodRequest($from, $until));
        $made = $provider->readOutsidePayments(new PaymentPeriodRequest($from, $until, new PaymentPageRequest('made-up')));

        $this->assertInstanceOf(PaymentOutsidePage::class, $page);
        $this->assertSame([], $page->payments);
        $this->assertInstanceOf(Refusal::class, $made);
        $this->assertSame(RefusalCode::Malformed, $made->code);
        $query = (string) parse_url($this->harness->square->requestsTo('GET', 'payments')[0]->url(), PHP_URL_QUERY);
        parse_str($query, $asked);
        $this->assertSame([RecordedSquare::LOCATION, SquareTerms::timeText($from), 'ASC'], [$asked['location_id'] ?? null, $asked['begin_time'] ?? null, $asked['sort_order'] ?? null]);
    }

    /**
     * A payout is read with its charges what it gave back and the fees kept from them and from itself.
     */
    public function test_a_payout_is_read_with_its_charges_what_it_gave_back_and_the_fees_kept_from_them_and_from_itself(): void
    {
        $paid = $this->harness->square->payout([['CHARGE', 10000, 319, 'PAYCHARGEONE'], ['CHARGE', 2500, 103, 'PAYCHARGETWO'], ['REFUND', -500, -15, 'PAYCHARGEONE']], 100);
        $this->harness->square->payout([['CHARGE', 700, 30, 'PAYINFLIGHT']], 0, 'SENT');
        $this->harness->clock->advance(60);

        $page = $this->harness->provider()->readSettlements(new PaymentPeriodRequest(new \DateTimeImmutable('@'.(SquareHarness::START - 3600)), new \DateTimeImmutable('@'.(SquareHarness::START + 3600))));

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $this->assertCount(1, $page->settlements, 'A payout not yet paid is not reported.');
        $payout = $page->settlements[0];
        $this->assertSame($paid, $payout->providerReference);
        $this->assertEquals([new Money(12500, 'USD'), new Money(500, 'USD'), new Money(507, 'USD'), null, new Money(11493, 'USD')], [$payout->gross, $payout->returned, $payout->fees, $payout->adjustments, $payout->net]);
        $this->assertSame(['PAYCHARGEONE', 'PAYCHARGETWO'], $payout->chargeProviderReferences);
        $this->assertCount(1, array_filter($this->harness->square->requests(), static fn (Request $request): bool => str_contains($request->url(), '/payout-entries')), 'Only the paid payout\'s entries are read.');
    }

    /**
     * A payout that took back more than it carried pays out below nothing, with its adjustments.
     */
    public function test_a_payout_that_took_back_more_than_it_carried_pays_out_below_nothing_with_its_adjustments(): void
    {
        $paid = $this->harness->square->payout([['CHARGE', 1000, 59, 'PAYSMALL'], ['REFUND', -4000, -100, 'PAYEARLIER'], ['DISPUTE', -2500, 0, 'PAYDISPUTED'], ['RESERVE_RELEASE', 300, 0, null]]);
        $this->harness->clock->advance(60);

        $page = $this->harness->provider()->readSettlements(new PaymentPeriodRequest(new \DateTimeImmutable('@'.(SquareHarness::START - 3600)), new \DateTimeImmutable('@'.(SquareHarness::START + 3600))));

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $payout = $page->settlements[0];
        $this->assertSame($paid, $payout->providerReference);
        $this->assertEquals([new Money(1000, 'USD'), new Money(6500, 'USD'), new Money(0, 'USD'), new Money(341, 'USD'), new Money(-5159, 'USD')], [$payout->gross, $payout->returned, $payout->fees, $payout->adjustments, $payout->net], 'Fees given back beyond those charged are an adjustment, beside the reserve released.');
        $this->assertSame(['PAYSMALL'], $payout->chargeProviderReferences);
    }

    /**
     * Take a payment through a checkout, as the member system does.
     *
     * @param  string  $reference  The system's reference.
     * @param  int  $amount  In cents.
     * @return array{0: string, 1: string} The reference and Square's id for the payment.
     */
    private function charge(string $reference, int $amount): array
    {
        $provider = $this->harness->provider();
        $outcome = $provider->completeCheckout($this->checkoutCompletion($provider, $reference, $amount, 'cnon:ok-'.bin2hex(random_bytes(4))));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $outcome);

        return [$reference, (string) $outcome->charge?->providerReference];
    }

    /**
     * A checkout begun, and its completion with a single-use token, as the core makes it.
     *
     * @param  SquareProvider  $provider  The provider.
     * @param  string  $reference  The system's reference.
     * @param  int  $amount  In cents.
     * @param  string  $token  The token.
     */
    private function checkoutCompletion(SquareProvider $provider, string $reference, int $amount, string $token): PaymentCheckoutCompletion
    {
        $start = $provider->beginCheckout(new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money($amount, 'USD'), false, 'Dues', null, null, null));
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);

        return new PaymentCheckoutCompletion($reference, 'key-'.$reference, new Money($amount, 'USD'), false, 'Dues', ['sourceId' => $token, 'checkout' => $start->providerReference], $start->providerReference);
    }
}
