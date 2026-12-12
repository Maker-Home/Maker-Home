<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentSubscriptionPayment;
use App\Contracts\Capabilities\PaymentSubscriptionPaymentPage;
use App\Contracts\Capabilities\PluginNonsense;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentAbility;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;
use Plugins\PayPal\PayPalApi;
use Plugins\PayPal\PayPalSettings;
use Plugins\PayPal\PayPalSubscriptionPayments;

/**
 * What the PayPal plugin reads as the payments of the subscriptions PayPal runs itself (docs/design.md
 * MIG-35): each completed payment received whose reference is a subscription's, read from PayPal's
 * transaction search as recorded, the clock stopped, with its payer's address. Every other record is left
 * out; the period is read in windows PayPal takes, a page of PayPal's at a time; a search PayPal does not
 * allow asks an admin, and one it fails is tried again later; and nothing of a payer or a payment is sent
 * that the search does not need, or logged.
 */
final class PayPalSubscriptionPaymentsTest extends TestCase
{
    /** The subscription the tests' payments are for. */
    private const string SUBSCRIPTION = 'I-PAYSUB0TEST01';

    /** The payer's address. */
    private const string PAYER = 'subscriber@example.org';

    /** The plugin's world, fresh for each test. */
    private PayPalHarness $harness;

    /**
     * A fresh world.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new PayPalHarness;
    }

    /**
     * The manifest declares it and its least authority is left as it was.
     */
    public function test_the_manifest_declares_it_and_its_least_authority_is_left_as_it_was(): void
    {
        $manifest = json_decode((string) file_get_contents(__DIR__.'/../manifest.json'), true);

        $this->assertIsArray($manifest);
        $this->assertContains(PaymentAbility::ReadsSubscriptionPayments->value, $manifest['abilities'] ?? []);
        $this->assertStringContainsString('Transaction search, and nothing else', (string) ($manifest['leastAuthority'] ?? ''));
    }

    /**
     * Only completed payments received for a subscription are kept.
     */
    public function test_only_completed_payments_received_for_a_subscription_are_kept(): void
    {
        $paypal = $this->harness->paypal;
        $kept = $paypal->transactsFor(self::SUBSCRIPTION, $this->within(1), '25.00', self::PAYER);
        $otherCode = $paypal->transactsFor('I-PAYSUB0TEST02', $this->within(2), '30.00', 'not an address', 'T0006');
        $paypal->transactsFor('5TY05013RG002845M', $this->within(3), '25.00', self::PAYER, 'T0006', 'S', 'TXN');
        $paypal->transactsFor('9AB12345CD678901E', $this->within(4), '25.00', self::PAYER, 'T0006', 'S', 'ODR');
        $paypal->transactsFor('PAP-8ZX12345AB', $this->within(5), '25.00', self::PAYER, 'T0006', 'S', 'PAP');
        $paypal->transactsFor(self::SUBSCRIPTION, $this->within(6), '-25.00', self::PAYER, 'T1107');
        $paypal->transactsFor(self::SUBSCRIPTION, $this->within(7), '25.00', self::PAYER, 'T0002', 'P');
        $paypal->transactsFor(self::SUBSCRIPTION, $this->within(8), '25.00', self::PAYER, 'T0002', 'D');
        $paypal->transactsFor(self::SUBSCRIPTION, $this->within(9), '0.00', self::PAYER);
        $paypal->transacts('T0006', $this->within(10), '40.00');

        $page = $this->harness->plugin()->listSubscriptionPayments($this->period());

        $this->assertInstanceOf(PaymentSubscriptionPaymentPage::class, $page);
        $this->assertSame([[self::SUBSCRIPTION, $kept, self::PAYER], ['I-PAYSUB0TEST02', $otherCode, null]], array_map(
            static fn (PaymentSubscriptionPayment $payment): array => [$payment->subscriptionKey, $payment->paymentReference, $payment->payerAddress],
            $page->payments,
        ), 'Any payment received of a subscription is kept, and a payer that is not an address is none.');
        $this->assertEquals([new Money(2500, 'USD'), new Money(3000, 'USD')], array_map(static fn (PaymentSubscriptionPayment $payment): Money => $payment->amount, $page->payments));
        $this->assertSame($this->within(1)->getTimestamp(), $page->payments[0]->at->getTimestamp());
        $this->assertNull($page->nextCursor);
    }

    /**
     * The period is read in windows of at most thirty one days the oldest first.
     */
    public function test_the_period_is_read_in_windows_of_at_most_thirty_one_days_the_oldest_first(): void
    {
        $now = $this->harness->clock->now();
        $period = new PaymentPeriodRequest($now->modify('-70 days'), $now);
        $first = $this->harness->paypal->transactsFor(self::SUBSCRIPTION, $now->modify('-65 days'), '25.00', self::PAYER);
        $last = $this->harness->paypal->transactsFor(self::SUBSCRIPTION, $now->modify('-2 days'), '25.00', self::PAYER);
        $plugin = $this->harness->plugin();

        $read = [];
        $cursor = null;
        do {
            $page = $plugin->listSubscriptionPayments(new PaymentPeriodRequest($period->from, $period->until, new PaymentPageRequest($cursor, 500)));
            $this->assertInstanceOf(PaymentSubscriptionPaymentPage::class, $page);
            array_push($read, ...array_map(static fn (PaymentSubscriptionPayment $payment): string => $payment->paymentReference, $page->payments));
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        $this->assertSame([$first, $last], $read);
        $windows = array_map(static fn (array $search): array => [$search['start_date'] ?? null, $search['end_date'] ?? null], $this->harness->paypal->searches());
        $this->assertSame([
            [self::format($period->from), self::format($period->from->modify('+31 days'))],
            [self::format($period->from->modify('+31 days')), self::format($period->from->modify('+62 days'))],
            [self::format($period->from->modify('+62 days')), self::format($period->until)],
        ], $windows);
    }

    /**
     * Pages follow the cursor and a cursor it did not give is malformed.
     */
    public function test_pages_follow_the_cursor_and_a_cursor_it_did_not_give_is_malformed(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->searchesInPagesOf(1);
        $payments = [
            $paypal->transactsFor(self::SUBSCRIPTION, $this->within(1), '25.00', self::PAYER),
            $paypal->transactsFor(self::SUBSCRIPTION, $this->within(2), '25.00', self::PAYER),
        ];
        $plugin = $this->harness->plugin();
        $period = $this->period();

        $first = $plugin->listSubscriptionPayments($period);
        $this->assertInstanceOf(PaymentSubscriptionPaymentPage::class, $first);
        $second = $plugin->listSubscriptionPayments(new PaymentPeriodRequest($period->from, $period->until, new PaymentPageRequest($first->nextCursor)));
        $this->assertInstanceOf(PaymentSubscriptionPaymentPage::class, $second);
        $before = count($paypal->searches());

        $this->assertSame([[$payments[0]], '0:2'], [array_map(static fn (PaymentSubscriptionPayment $payment): string => $payment->paymentReference, $first->payments), $first->nextCursor]);
        $this->assertSame([[$payments[1]], null], [array_map(static fn (PaymentSubscriptionPayment $payment): string => $payment->paymentReference, $second->payments), $second->nextCursor]);
        foreach (['1:1', '0:0', '00:1', 'x:1', '0', $payments[0], '0:1:1'] as $foreign) {
            $refused = $plugin->listSubscriptionPayments(new PaymentPeriodRequest($period->from, $period->until, new PaymentPageRequest($foreign)));
            $this->assertInstanceOf(Refusal::class, $refused, "{$foreign} is no cursor this read gave.");
            $this->assertSame(RefusalCode::InvalidArgument, $refused->code);
        }
        $this->assertCount($before, $paypal->searches(), 'A cursor it did not give asks PayPal nothing.');
        $this->assertSame(['2', '100'], [$paypal->searches()[1]['page'] ?? null, $paypal->searches()[1]['page_size'] ?? null], 'The page asked for is PayPal\'s page, of the size the page asks.');
    }

    /**
     * The pages of one reading share one access token until it nears its end.
     */
    public function test_the_pages_of_one_reading_share_one_access_token_until_it_nears_its_end(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->transactsFor(self::SUBSCRIPTION, $this->within(1), '25.00', self::PAYER);
        $plugin = $this->harness->plugin();
        $before = $paypal->tokensAsked();

        foreach ([1, 2, 3] as $page) {
            $this->assertInstanceOf(PaymentSubscriptionPaymentPage::class, $plugin->listSubscriptionPayments($this->period()));
        }
        $shared = $paypal->tokensAsked() - $before;
        // The recorded token lasts 32,400 seconds; a minute before that it is no longer used.
        $this->harness->clock->advance(32_400 - PayPalApi::TOKEN_MARGIN_SECONDS);
        $plugin->listSubscriptionPayments($this->period());

        $this->assertSame(1, $shared, 'Three pages, one token.');
        $this->assertSame(2, $paypal->tokensAsked() - $before, 'A token near its end is not used again.');
    }

    /**
     * A token run out asks one new one and a second refusal or a 403 asks an admin.
     */
    public function test_a_token_run_out_asks_one_new_one_and_a_second_refusal_or_a_403_asks_an_admin(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->transactsFor(self::SUBSCRIPTION, $this->within(1), '25.00', self::PAYER);
        $before = $paypal->tokensAsked();
        $paypal->searchTokenRunsOut();

        $page = $this->harness->plugin()->listSubscriptionPayments($this->period());
        $asked = $paypal->tokensAsked() - $before;
        $paypal->searchTokenRunsOut(2);
        $again = $this->harness->plugin()->listSubscriptionPayments($this->period());
        $paypal->refusesSearch();
        $forbidden = $this->harness->plugin()->listSubscriptionPayments($this->period());

        $this->assertInstanceOf(PaymentSubscriptionPaymentPage::class, $page);
        $this->assertCount(1, $page->payments);
        $this->assertSame(2, $asked, 'One for the read, and one new one after the 401.');
        foreach ([$again, $forbidden] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame([RefusalCode::SettingsNeeded, 'PayPal does not let the plugin search the account\'s transactions. Turn on Transaction search for the account\'s REST app.'], [$refused->code, $refused->message]);
        }
    }

    /**
     * PayPal failing on its side is unavailable and an answer not in JSON is nonsense.
     */
    public function test_paypal_failing_on_its_side_is_unavailable_and_an_answer_not_in_json_is_nonsense(): void
    {
        $this->harness->paypal->respondsNextSearch(200, '<html><body>Maintenance</body></html>', 'text/html');
        try {
            $this->harness->plugin()->listSubscriptionPayments($this->period());
            $this->fail('An answer not in JSON is not of the shape PayPal documents.');
        } catch (PluginNonsense $nonsense) {
            $this->assertSame('PayPal\'s transaction search did not answer in JSON.', $nonsense->getMessage());
        }
        $this->harness->paypal->respondsNextSearch(200, '{"transaction_details": "none"}', 'application/json');
        try {
            $this->harness->plugin()->listSubscriptionPayments($this->period());
            $this->fail('An answer without its list is not of the shape PayPal documents.');
        } catch (PluginNonsense) {
        }
        $this->harness->paypal->refusesSearch(503);

        $refused = $this->harness->plugin()->listSubscriptionPayments($this->period());
        $unset = $this->harness->plugin(['clientSecret' => null])->listSubscriptionPayments($this->period());

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::Unavailable, $refused->code);
        $this->assertInstanceOf(Refusal::class, $unset);
        $this->assertSame(RefusalCode::Unavailable, $unset->code, 'Settings not complete are refused before anything is asked.');
    }

    /**
     * The search asks the dates its fields and its page and nothing else of the sandbox alone.
     */
    public function test_the_search_asks_the_dates_its_fields_and_its_page_and_nothing_else_of_the_sandbox_alone(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->transactsFor(self::SUBSCRIPTION, $this->within(1), '25.00', self::PAYER);
        $before = count($paypal->requests());

        $page = $this->harness->plugin()->listSubscriptionPayments($this->period());

        $this->assertInstanceOf(PaymentSubscriptionPaymentPage::class, $page);
        $searches = $paypal->searches();
        $this->assertCount(1, $searches);
        $query = $searches[0];
        ksort($query);
        $this->assertSame([
            'balance_affecting_records_only' => 'Y',
            'end_date' => self::format($this->period()->until),
            'fields' => PayPalSubscriptionPayments::FIELDS,
            'page' => '1',
            'page_size' => '100',
            'start_date' => self::format($this->period()->from),
        ], $query);
        $made = array_slice($paypal->requests(), $before);
        $this->assertNotSame([], $made);
        foreach ($made as $request) {
            $this->assertStringStartsWith(PayPalSettings::API[PayPalSettings::SANDBOX].'/', $request->url(), 'With the sandbox set, every call goes to the sandbox.');
            $this->assertStringNotContainsString(PayPalHarness::ACCOUNT_EMAIL, self::sent($request), 'No address of the organization is sent.');
            $this->assertStringNotContainsString(self::PAYER, self::sent($request), 'No address of a payer is sent.');
        }
    }

    /**
     * No id, amount or address is logged.
     */
    public function test_no_id_amount_or_address_is_logged(): void
    {
        $paypal = $this->harness->paypal;
        $payment = $paypal->transactsFor(self::SUBSCRIPTION, $this->within(1), '25.37', self::PAYER);
        $paypal->transactsFor(self::SUBSCRIPTION, $this->within(2), '25.37', self::PAYER, 'T0002', 'P');
        $paypal->searchesInPagesOf(1);
        $plugin = $this->harness->plugin();

        $cursor = null;
        do {
            $page = $plugin->listSubscriptionPayments(new PaymentPeriodRequest($this->period()->from, $this->period()->until, new PaymentPageRequest($cursor)));
            $this->assertInstanceOf(PaymentSubscriptionPaymentPage::class, $page);
            $cursor = $page->nextCursor;
        } while ($cursor !== null);
        $paypal->refusesSearch();
        $plugin->listSubscriptionPayments($this->period());

        $logged = (string) json_encode($this->harness->log->entries());
        foreach ([self::SUBSCRIPTION, $payment, '25.37', '2537', self::PAYER] as $secret) {
            $this->assertStringNotContainsString($secret, $logged, 'Nothing of a payment or its payer is logged.');
        }
    }

    /**
     * A week of the past, ended a day ago.
     */
    private function period(): PaymentPeriodRequest
    {
        $now = $this->harness->clock->now();

        return new PaymentPeriodRequest($now->modify('-8 days'), $now->modify('-1 day'));
    }

    /**
     * A moment some hours into the period.
     *
     * @param  int  $hours  How many hours.
     */
    private function within(int $hours): \DateTimeImmutable
    {
        return $this->period()->from->modify("+{$hours} hours");
    }

    /**
     * A moment as the search is asked for it.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private static function format(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * What a request carried: its address, its headers and its body.
     *
     * @param  Request  $request  The request.
     */
    private static function sent(Request $request): string
    {
        return $request->url().' '.json_encode($request->headers()).' '.$request->body();
    }
}
