<?php

declare(strict_types=1);

namespace Plugins\Square\Tests;

use App\Contracts\Capabilities\ExternalPayment;
use App\Contracts\Capabilities\ExternalPaymentPage;
use App\Contracts\Capabilities\PaymentCheckout;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutResult;
use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentSettlement;
use App\Contracts\Capabilities\PaymentSettlementItem;
use App\Contracts\Capabilities\PaymentSettlementPage;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Payments\PaymentSettlementItemType;
use App\Enums\ReadIn\ExternalSaleChannel;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;
use Plugins\Square\SquarePlugin;
use Plugins\Square\SquareTerms;
use Tests\Support\Integrations\Conformance\PaymentInterfaceConformance;

/**
 * What the Square plugin reads over a period (docs/design.md PAY-51, PAY-61, PAY-62): the payments
 * taken at the seller's register, each with its share of the tax its order collected, what was given back
 * of it, its location's name and its customer where there is one, read again when it changed; a payment
 * the member system started there marked with the system's own reference so it is never read in twice;
 * and what Square paid out at every location, with the fees it kept, once it is paid.
 */
final class SquareReadingTest extends TestCase
{
    /** The plugin's world, fresh for each test. */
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
        $sale = $this->harness->square->registerSale(2140, 140, 'CUSTDESKBUYER', 'buyer@example.org');
        $walkIn = $this->harness->square->registerSale(500, 35);
        $own = $this->charge('dues-'.PaymentInterfaceConformance::randomPart(random_bytes(8)), 4500);
        $this->charge('dues-'.str_repeat('z', 50).PaymentInterfaceConformance::randomPart(random_bytes(8)), 3000);
        $untagged = $this->harness->square->ownPaymentWithoutReference(1500);
        $this->harness->clock->advance(60);

        $pages = $this->readAll($this->period());

        $this->assertCount(4, $pages, 'Each location is read by the time payments were made and by the time they changed.');
        $this->assertSame([$sale, $walkIn], self::ids($pages[0]->payments));
        [$first, $second] = $pages[0]->payments;
        $this->assertSame([2140, 140, 'Front desk', 'buyer@example.org', 'CUSTDESKBUYER', null, null, null], [$first->amount->amount, $first->tax?->amount, $first->location, $first->payerAddress, $first->providerCustomerReference, $first->referenceId, $first->givenBack, $first->givenBackTax]);
        $this->assertSame([35, null, null, null], [$second->tax?->amount, $second->payerAddress, $second->providerCustomerReference, $second->referenceId], 'A sale with no customer belongs to nobody.');
        $this->assertSame([], $pages[1]->payments, 'Nothing made before the period changed in it.');
        $this->assertSame([$own[1], $untagged], self::ids($pages[2]->payments), 'A payment of its own whose reference Square kept only as its digest is left out, since it cannot be marked as its own; one of the application with no reference of the system\'s is read in.');
        $this->assertSame([$own[0], 'Online', null], [$pages[2]->payments[0]->referenceId, $pages[2]->payments[0]->location, $pages[2]->payments[1]->referenceId], 'A payment the member system started carries its reference, so it is not read in again.');
    }

    /**
     * A payment made on a Square invoice is read on the channel Invoice and a register sale on Register.
     */
    public function test_a_payment_made_on_a_square_invoice_is_read_on_the_channel_invoice_and_a_register_sale_on_register(): void
    {
        $sale = $this->harness->square->registerSale(2140, 140);
        $invoice = $this->harness->square->invoicePaid(5350, 350);
        $this->harness->clock->advance(60);

        $page = $this->readAll($this->period())[0];

        $this->assertSame([$sale, $invoice], self::ids($page->payments));
        $this->assertSame([ExternalSaleChannel::Register, ExternalSaleChannel::Invoice], array_map(static fn (ExternalPayment $payment): ExternalSaleChannel => $payment->channel, $page->payments));
        $this->assertSame([5350, 350, 'Front desk', null], [$page->payments[1]->amount->amount, $page->payments[1]->tax?->amount, $page->payments[1]->location, $page->payments[1]->referenceId], 'It is read as any other payment of the location, with its order\'s tax.');
        $this->assertSame([], array_values(array_filter($this->harness->square->requests(), static fn (Request $request): bool => str_contains($request->url(), '/invoices'))), 'Nothing of the invoice is asked of Square.');
    }

    /**
     * A payment Square answers with no application details is read on the channel Register.
     */
    public function test_a_payment_with_no_application_details_is_read_on_the_channel_register(): void
    {
        $sale = $this->harness->square->saleWithoutApplicationDetails(1070, 70);
        $this->harness->clock->advance(60);

        $page = $this->readAll($this->period())[0];

        $this->assertSame([$sale], self::ids($page->payments));
        $this->assertSame([ExternalSaleChannel::Register, 1070, 70], [$page->payments[0]->channel, $page->payments[0]->amount->amount, $page->payments[0]->tax?->amount]);
    }

    /**
     * A register sale given back later is read again by the time it changed with what was given back.
     */
    public function test_a_register_sale_given_back_later_is_read_again_by_the_time_it_changed_with_what_was_given_back(): void
    {
        $sale = $this->harness->square->registerSale(2140, 140);
        $this->harness->clock->advance(60);
        $before = $this->readAll($this->period());
        $this->harness->clock->advance(86_400);
        $this->harness->square->refundAtRegister($sale, 1070, 70);
        $this->harness->clock->advance(60);

        $after = $this->readAll(new PaymentPeriodRequest(new \DateTimeImmutable('@'.(SquareHarness::START + 86_400)), new \DateTimeImmutable('@'.(SquareHarness::START + 86_400 + 3600))));

        $this->assertSame([$sale], self::ids($before[0]->payments));
        $this->assertNull($before[0]->payments[0]->givenBack);
        $this->assertSame([], $after[0]->payments, 'It was not made in the later period.');
        $this->assertSame([$sale], self::ids($after[1]->payments), 'It changed in the later period, so it is read again as it now stands.');
        $read = $after[1]->payments[0];
        $this->assertSame([2140, 140, 1070, 70], [$read->amount->amount, $read->tax?->amount, $read->givenBack?->amount, $read->givenBackTax?->amount]);
        $asked = self::queryOf($this->harness->square->requestsTo('GET', 'payments')[array_key_last($this->harness->square->requestsTo('GET', 'payments')) - 2]);
        $this->assertSame(['UPDATED_AT', 'ASC'], [$asked['sort_field'] ?? null, $asked['sort_order'] ?? null]);
    }

    /**
     * An order paid in two parts shares its tax by the amounts and a known customer gives the address.
     */
    public function test_an_order_paid_in_two_parts_shares_its_tax_by_the_amounts_and_a_known_customer_gives_the_address(): void
    {
        $customer = $this->harness->square->customerWithAddress('member@example.org');
        [$larger, $smaller] = $this->harness->square->registerSaleInParts([1000, 500], 100, $customer);
        $this->harness->clock->advance(60);

        $page = $this->readAll($this->period())[0];

        $this->assertSame([$larger, $smaller], self::ids($page->payments));
        $this->assertSame([66, 34], [$page->payments[0]->tax?->amount, $page->payments[1]->tax?->amount], 'The tax is counted once, shared by the amounts, the rest to the last.');
        $this->assertSame(['member@example.org', 'member@example.org'], [$page->payments[0]->payerAddress, $page->payments[1]->payerAddress], 'Square\'s customer gives the address the register took none of.');
        $this->assertCount(1, $this->harness->square->requestsTo('POST', 'customers/bulk-retrieve'), 'The customers of a page are read in one call.');
    }

    /**
     * An order paid in three parts and given back in part gives back the tax of the part refunded only, held to what it collected.
     */
    public function test_an_order_paid_in_three_parts_and_given_back_in_part_gives_back_the_tax_of_the_part_refunded_only_held_to_what_it_collected(): void
    {
        $parts = $this->harness->square->registerSaleInParts([1000, 1000, 1000], 210);
        $this->harness->square->refundAtRegister($parts[2], 990, 209);
        $this->harness->square->refundAtRegister($parts[0], 500, 30);
        $this->harness->clock->advance(60);

        $page = $this->harness->plugin()->listExternalPayments($this->period());

        $this->assertInstanceOf(ExternalPaymentPage::class, $page, 'The page is read, where a share past the tax made it unreadable for good.');
        $this->assertSame($parts, self::ids($page->payments));
        $this->assertSame([70, 70, 70], array_map(static fn (ExternalPayment $payment): ?int => $payment->tax?->amount, $page->payments));
        $givenBack = array_map(static fn (ExternalPayment $payment): ?int => $payment->givenBackTax?->amount, $page->payments);
        $this->assertSame([30, null, 70], $givenBack, 'Each refund\'s tax belongs to its own payment, held to the tax that payment collected; nothing goes to a part that was not refunded.');
    }

    /**
     * One return given back to two payments gives out its tax in the order of the refunds, never past what it returned.
     */
    public function test_one_return_given_back_to_two_payments_gives_out_its_tax_in_the_order_of_the_refunds_never_past_what_it_returned(): void
    {
        [$card, $cash] = $this->harness->square->registerSaleInParts([2000, 2000], 400);
        $this->harness->square->returnAtRegister([$card => 1000, $cash => 1000], [], 100);
        $this->harness->clock->advance(60);

        $page = $this->harness->plugin()->listExternalPayments($this->period());

        $this->assertInstanceOf(ExternalPaymentPage::class, $page);
        $this->assertSame([$card, $cash], self::ids($page->payments));
        $this->assertSame([100, null], array_map(static fn (ExternalPayment $payment): ?int => $payment->givenBackTax?->amount, $page->payments), 'The card\'s refund came first and takes the whole 1.00 of tax the return gave back; the cash is given none of it.');
    }

    /**
     * A failed payment is not read in and a cursor it did not give is refused.
     */
    public function test_a_failed_payment_is_not_read_in_and_a_cursor_it_did_not_give_is_refused(): void
    {
        $plugin = $this->harness->plugin(['registerLocationIds' => null]);
        $plugin->completeCheckout($this->checkoutCompletion($plugin, 'declined-'.PaymentInterfaceConformance::randomPart(random_bytes(8)), 900, 'cnon:tryAgainLater-'.bin2hex(random_bytes(4))));
        $this->harness->clock->advance(60);
        $from = new \DateTimeImmutable('@'.(SquareHarness::START - 3600));
        $until = new \DateTimeImmutable('@'.(SquareHarness::START + 3600));

        $page = $plugin->listExternalPayments(new PaymentPeriodRequest($from, $until));
        $made = $plugin->listExternalPayments(new PaymentPeriodRequest($from, $until, new PaymentPageRequest('made-up')));
        $past = $plugin->listExternalPayments(new PaymentPeriodRequest($from, $until, new PaymentPageRequest('2:')));
        $lapsed = $plugin->listExternalPayments(new PaymentPeriodRequest($from, $until, new PaymentPageRequest('0:an-expired-cursor')));

        $this->assertInstanceOf(ExternalPaymentPage::class, $page);
        $this->assertSame([], $page->payments);
        $this->assertSame('1:', $page->nextCursor, 'A cursor is the place reached, a colon and Square\'s own cursor there.');
        foreach ([$made, $past] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::InvalidArgument, $refused->code);
        }
        $this->assertInstanceOf(Refusal::class, $lapsed);
        $this->assertSame(RefusalCode::Unavailable, $lapsed->code, 'A cursor Square no longer takes begins the period again.');
        $asked = self::queryOf($this->harness->square->requestsTo('GET', 'payments')[0]);
        $this->assertSame([RecordedSquare::LOCATION, SquareTerms::timeText($from), 'ASC'], [$asked['location_id'] ?? null, $asked['begin_time'] ?? null, $asked['sort_order'] ?? null]);
    }

    /**
     * A page square continues carries square's own cursor as it is.
     */
    public function test_a_page_square_continues_carries_square_s_own_cursor_as_it_is(): void
    {
        foreach (range(1, 3) as $sale) {
            $this->harness->square->registerSale(100 * $sale, 7);
        }
        $this->harness->clock->advance(60);
        $plugin = $this->harness->plugin();

        $first = $plugin->listExternalPayments(new PaymentPeriodRequest($this->period()->from, $this->period()->until, new PaymentPageRequest(null, 2)));

        $this->assertInstanceOf(ExternalPaymentPage::class, $first);
        $this->assertSame('0:page-2', $first->nextCursor);
        $second = $plugin->listExternalPayments(new PaymentPeriodRequest($this->period()->from, $this->period()->until, new PaymentPageRequest($first->nextCursor, 2)));
        $this->assertInstanceOf(ExternalPaymentPage::class, $second);
        $this->assertCount(1, $second->payments);
        $this->assertSame('1:', $second->nextCursor);
    }

    /**
     * A payout is read with its charges what it gave back and the fees kept from them and from itself.
     */
    public function test_a_payout_is_read_with_its_charges_what_it_gave_back_and_the_fees_kept_from_them_and_from_itself(): void
    {
        $paid = $this->harness->square->payout([['CHARGE', 10000, 319, 'PAYCHARGEONE'], ['CHARGE', 2500, 103, 'PAYCHARGETWO'], ['REFUND', -500, -15, 'PAYCHARGEONE'], ['DEPOSIT_FEE', -150, 0, null]], 100);
        $this->harness->square->payout([['CHARGE', 700, 30, 'PAYFAILED']], 0, 'FAILED');
        $this->harness->clock->advance(60);

        $page = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $this->assertCount(1, $page->settlements, 'A payout that failed is not reported.');
        $payout = $page->settlements[0];
        $this->assertSame($paid, $payout->providerReference);
        $this->assertEquals([new Money(12500, 'USD'), new Money(500, 'USD'), new Money(657, 'USD'), null, new Money(11343, 'USD')], [$payout->gross, $payout->returned, $payout->fees, $payout->adjustments, $payout->net], 'A deposit\'s fee is a fee, never an adjustment.');
        $this->assertSame(['PAYCHARGEONE', 'PAYCHARGETWO'], $payout->chargeProviderReferences);
        $this->assertCount(1, array_filter($this->harness->square->requests(), static fn (Request $request): bool => str_contains($request->url(), '/payout-entries')), 'Only the paid payout\'s entries are read.');
    }

    /**
     * A payout is read with each of its items, their amounts and fees, a fee the entries do not account for among them.
     */
    public function test_a_payout_is_read_with_each_of_its_items_their_amounts_and_fees(): void
    {
        $paid = $this->harness->square->payout([['CHARGE', 10000, 319, 'PAYCHARGEONE'], ['REFUND', -500, -15, 'PAYCHARGEONE'], ['DISPUTE', -2500, 0, 'PAYDISPUTED'], ['DEPOSIT_FEE', -150, 0, null]], 100);
        $this->harness->clock->advance(60);

        $page = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $items = array_map(static fn (PaymentSettlementItem $item): array => [$item->type, $item->amount->amount, $item->fee->amount], $page->settlements[0]->items);
        $this->assertSame([
            [PaymentSettlementItemType::Payment, 10000, 319],
            [PaymentSettlementItemType::Refund, -500, -15],
            [PaymentSettlementItemType::Dispute, -2500, 0],
            [PaymentSettlementItemType::Fee, -150, 0],
            [PaymentSettlementItemType::Fee, -100, 0],
        ], $items);
        $this->assertSame(['PAYCHARGEONE', 'REFUNDOFPAYCHARGEONE', 'DISPUTEOFPAYDISPUTED'], array_map(static fn (PaymentSettlementItem $item): string => $item->providerReference, array_slice($page->settlements[0]->items, 0, 3)));
        $this->assertSame($paid.'-unitemized', $page->settlements[0]->items[4]->providerReference);
    }

    /**
     * A page with a payout on its way is refused until it is paid and every location's payouts are read.
     */
    public function test_a_page_with_a_payout_on_its_way_is_refused_until_it_is_paid_and_every_location_s_payouts_are_read(): void
    {
        $sent = $this->harness->square->payout([['CHARGE', 700, 30, 'PAYINFLIGHT']], 0, 'SENT');
        $desk = $this->harness->square->payout([['CHARGE', 2000, 60, 'PAYATDESK']], 0, 'PAID', RecordedSquare::REGISTER_LOCATION);
        $this->harness->clock->advance(60);
        $plugin = $this->harness->plugin();

        $onItsWay = $plugin->listSettlements($this->period());
        $this->harness->square->settlePayout($sent, 'PAID');
        $online = $plugin->listSettlements($this->period());
        $this->assertInstanceOf(PaymentSettlementPage::class, $online);
        $atDesk = $plugin->listSettlements(new PaymentPeriodRequest($this->period()->from, $this->period()->until, new PaymentPageRequest($online->nextCursor)));

        $this->assertInstanceOf(Refusal::class, $onItsWay);
        $this->assertSame(RefusalCode::Unavailable, $onItsWay->code, 'The core reads the period again once the payout is paid.');
        $this->assertSame([[$sent], '1:'], [array_map(static fn (PaymentSettlement $settlement): string => $settlement->providerReference, $online->settlements), $online->nextCursor]);
        $this->assertInstanceOf(PaymentSettlementPage::class, $atDesk);
        $this->assertSame([[$desk], null], [array_map(static fn (PaymentSettlement $settlement): string => $settlement->providerReference, $atDesk->settlements), $atDesk->nextCursor]);
    }

    /**
     * A payout that took back more than it carried pays out below nothing, with its adjustments.
     */
    public function test_a_payout_that_took_back_more_than_it_carried_pays_out_below_nothing_with_its_adjustments(): void
    {
        $paid = $this->harness->square->payout([['CHARGE', 1000, 59, 'PAYSMALL'], ['REFUND', -4000, -100, 'PAYEARLIER'], ['DISPUTE', -2500, 0, 'PAYDISPUTED'], ['RESERVE_RELEASE', 300, 0, null]]);
        $this->harness->clock->advance(60);

        $page = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $payout = $page->settlements[0];
        $this->assertSame($paid, $payout->providerReference);
        $this->assertEquals([new Money(1000, 'USD'), new Money(6500, 'USD'), new Money(0, 'USD'), new Money(341, 'USD'), new Money(-5159, 'USD')], [$payout->gross, $payout->returned, $payout->fees, $payout->adjustments, $payout->net], 'Fees given back beyond those charged are an adjustment, beside the reserve released.');
        $this->assertSame(['PAYSMALL'], $payout->chargeProviderReferences);
    }

    /**
     * The hour around the world's start.
     */
    private function period(): PaymentPeriodRequest
    {
        return new PaymentPeriodRequest(new \DateTimeImmutable('@'.(SquareHarness::START - 3600)), new \DateTimeImmutable('@'.(SquareHarness::START + 3600)));
    }

    /**
     * Every page of the outside payments of a period, in turn.
     *
     * @param  PaymentPeriodRequest  $period  The period.
     * @return list<ExternalPaymentPage>
     */
    private function readAll(PaymentPeriodRequest $period): array
    {
        $plugin = $this->harness->plugin();
        $pages = [];
        $cursor = null;
        do {
            $page = $plugin->listExternalPayments(new PaymentPeriodRequest($period->from, $period->until, new PaymentPageRequest($cursor)));
            $this->assertInstanceOf(ExternalPaymentPage::class, $page);
            $pages[] = $page;
            $cursor = $page->nextCursor;
        } while ($cursor !== null && count($pages) < 10);

        return $pages;
    }

    /**
     * Square's ids of some payments.
     *
     * @param  list<ExternalPayment>  $payments  The payments.
     * @return list<string>
     */
    private static function ids(array $payments): array
    {
        return array_map(static fn (ExternalPayment $payment): string => $payment->providerReference, $payments);
    }

    /**
     * The query of a request.
     *
     * @param  Request  $request  The request.
     * @return array<array-key, mixed>
     */
    private static function queryOf(Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query;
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
        $plugin = $this->harness->plugin();
        $outcome = $plugin->completeCheckout($this->checkoutCompletion($plugin, $reference, $amount, 'cnon:ok-'.bin2hex(random_bytes(4))));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $outcome);

        return [$reference, (string) $outcome->charge?->providerReference];
    }

    /**
     * A checkout begun, and its completion with a single-use token, as the core makes it.
     *
     * @param  SquarePlugin  $plugin  The plugin.
     * @param  string  $reference  The system's reference.
     * @param  int  $amount  In cents.
     * @param  string  $token  The token.
     */
    private function checkoutCompletion(SquarePlugin $plugin, string $reference, int $amount, string $token): PaymentCheckoutCompletion
    {
        $start = $plugin->createCheckout(new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money($amount, 'USD'), false, 'Dues', null, null, null));
        $this->assertInstanceOf(PaymentCheckout::class, $start);

        return new PaymentCheckoutCompletion($reference, 'key-'.$reference, new Money($amount, 'USD'), false, 'Dues', ['sourceId' => $token, 'checkout' => $start->providerReference], $start->providerReference);
    }
}
