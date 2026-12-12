<?php

declare(strict_types=1);

namespace Plugins\AffiniPay\Tests;

use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentTransaction;
use App\Contracts\Capabilities\PaymentTransactionPage;
use App\Contracts\Capabilities\PluginNonsense;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentAbility;
use App\Support\Refusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plugins\AffiniPay\GatewayApi;
use Plugins\AffiniPay\GatewayEvent;
use Plugins\AffiniPay\TransactionReading;

/**
 * The account's charges and refunds, listed one by one for the reconciliation (docs/design.md PAY-14):
 * the search the plugin sends, its paging by `total_entries`, what each type and status of transaction
 * reports, a period not settled yet, a cursor it did not give, the gateway's refusals, and that no payer's
 * name, email address or card reaches the value or the log. The gateway is recorded, and nothing leaves the
 * process.
 */
final class AffiniPayTransactionReadingTest extends TestCase
{
    /** The payer's details a transaction's method carries, which nothing read may hold. */
    private const array PAYER = ['name' => 'Sample Payer Name', 'email' => 'payer@example.test', 'number' => '************4242'];

    private AffiniPayHarness $harness;

    /**
     * A harness of the plugin's own, with the gateway recorded.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new AffiniPayHarness;
    }

    /**
     * The plugin declares that it lists its transactions and implements the call.
     */
    public function test_the_plugin_declares_that_it_lists_its_transactions_and_implements_the_call(): void
    {
        $this->assertContains(PaymentAbility::ReportsTransactions, AffiniPayHarness::manifest()->abilities);
        $this->assertNotInstanceOf(Refusal::class, $this->harness->plugin()->listTransactions($this->period()));
    }

    /**
     * One call sends one search of the period in utc by page size and order with no account and the key.
     */
    public function test_one_call_sends_one_search_of_the_period_in_utc_by_page_size_and_order_with_no_account_and_the_key(): void
    {
        $period = $this->period();

        $this->harness->plugin()->listTransactions(new PaymentPeriodRequest($period->from, $period->until, new PaymentPageRequest(null, 250)));

        $requests = $this->harness->gateway->requests();
        $this->assertCount(1, $requests, 'One call asks the gateway once.');
        $this->assertSame(GatewayApi::ADDRESS.'/v1/transactions', strtok($requests[0]->url(), '?'));
        parse_str((string) parse_url($requests[0]->url(), PHP_URL_QUERY), $query);
        $this->assertSame([
            'start_date' => $period->from->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
            'end_date' => $period->until->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
            'page' => '1',
            'page_size' => '50',
            'order_by' => 'created',
        ], $query, 'The period\'s ends, the first page, half of at most 100, by when each was made, and no account, so every account is read.');
        $this->assertTrue($requests[0]->hasHeader('Authorization', 'Basic '.base64_encode(RecordedGateway::SECRET_KEY.':')));
    }

    /**
     * A period is read to its last page by total entries.
     */
    public function test_a_period_is_read_to_its_last_page_by_total_entries(): void
    {
        for ($index = 0; $index < 5; $index++) {
            $this->keep('CHARGE', 'COMPLETED', 1_000 + $index, $this->inPeriod($index));
        }

        [$read, $cursors] = $this->readAll(4);

        $this->assertSame(['2:2', '3:4', null], $cursors, 'Five transactions at two a page, half the limit of four, are three pages.');
        $this->assertSame([1_000, 1_001, 1_002, 1_003, 1_004], array_map(static fn (PaymentTransaction $transaction): int => $transaction->amount->amount, $read));
        parse_str((string) parse_url($this->harness->gateway->requests()[0]->url(), PHP_URL_QUERY), $query);
        $this->assertSame('2', $query['page_size'] ?? null);
    }

    /**
     * A page of records that each report a charge and its void reports no more than the limit.
     */
    public function test_a_page_of_voided_charges_reports_no_more_than_the_limit(): void
    {
        for ($index = 0; $index < 3; $index++) {
            $this->keep('CHARGE', 'VOIDED', 3_000, $this->inPeriod($index), ['amount_refunded' => 0, 'modified' => self::moment($this->inPeriod(30 + $index))]);
        }

        [$read, $cursors] = $this->readAll(4);

        $this->assertCount(6, $read, 'Each voided charge is a charge and a refund.');
        $this->assertSame(['2:2', null], $cursors, 'Two records a page, so no page reports more than four.');
    }

    /**
     * A gateway that answers pages smaller than asked loses nothing.
     */
    public function test_a_gateway_that_answers_pages_smaller_than_asked_loses_nothing(): void
    {
        for ($index = 0; $index < 7; $index++) {
            $this->keep('CHARGE', 'COMPLETED', 1_000 + $index, $this->inPeriod($index));
        }
        $this->harness->gateway->searchPageSizeServed = 2;

        [$read, $cursors] = $this->readAll(10);

        $this->assertSame([1_000, 1_001, 1_002, 1_003, 1_004, 1_005, 1_006], array_map(static fn (PaymentTransaction $transaction): int => $transaction->amount->amount, $read), 'Asked five a page and answered two, every one is read.');
        $this->assertSame(['2:2', '3:4', '4:6', null], $cursors);
    }

    /**
     * A charge taken is reported and a hold a hold let go and a failed charge are not.
     */
    public function test_a_charge_taken_is_reported_and_a_hold_a_hold_let_go_and_a_failed_charge_are_not(): void
    {
        $taken = $this->keep('CHARGE', 'AUTHORIZED', 2_500, $this->inPeriod(1), ['data' => [GatewayEvent::REFERENCE_KEY => 'charge-made-here-0001']]);
        $completed = $this->keep('CHARGE', 'COMPLETED', 1_200, $this->inPeriod(2));
        $this->keep('CHARGE', 'AUTHORIZED', 900, $this->inPeriod(3), ['auto_capture' => false]);
        $this->keep('CHARGE', 'VOIDED', 800, $this->inPeriod(4), ['auto_capture' => false]);
        $this->keep('CHARGE', 'FAILED', 700, $this->inPeriod(5), ['failure_code' => 'card_declined']);

        $page = $this->read();

        $this->assertSame([
            [$taken['id'], 'charge', null, 2_500, 'USD', 'charge-made-here-0001', $this->inPeriod(1)->getTimestamp()],
            [$completed['id'], 'charge', null, 1_200, 'USD', null, $this->inPeriod(2)->getTimestamp()],
        ], $this->rows($page), 'A charge taken carries the system\'s own id where it was made here.');
        $this->assertNull($page->nextCursor);
    }

    /**
     * A pending charge is not reported and one warning counts them.
     */
    public function test_a_pending_charge_is_not_reported_and_one_warning_counts_them(): void
    {
        $this->keep('CHARGE', 'PENDING', 1_000, $this->inPeriod(1));
        $this->keep('REFUND', 'PENDING', 400, $this->inPeriod(2), ['charge_id' => 'txn_some_charge']);

        $page = $this->read();

        $this->assertSame([], $page->transactions);
        $warnings = $this->warnings();
        $this->assertCount(1, $warnings);
        $this->assertSame(['pending' => 2], $warnings[0]['context']);
    }

    /**
     * A charge taken and then voided is a charge and a refund of it.
     */
    public function test_a_charge_taken_and_then_voided_is_a_charge_and_a_refund_of_it(): void
    {
        $voidedAt = $this->inPeriod(30);
        $charge = $this->keep('CHARGE', 'VOIDED', 3_000, $this->inPeriod(1), ['amount_refunded' => 500, 'modified' => self::moment($voidedAt)]);

        $page = $this->read();

        $this->assertSame([
            [$charge['id'], 'charge', null, 3_000, 'USD', null, $this->inPeriod(1)->getTimestamp()],
            [$charge['id'].':voided', 'refund', $charge['id'], 2_500, 'USD', null, $voidedAt->getTimestamp()],
        ], $this->rows($page), 'The void gives back what was left of the charge, when it was voided.');
    }

    /**
     * A refund names its charge and a credit names none.
     */
    public function test_a_refund_names_its_charge_and_a_credit_names_none(): void
    {
        $refund = $this->keep('REFUND', 'COMPLETED', 600, $this->inPeriod(1), ['charge_id' => 'txn_the_charge_given_back']);
        $credit = $this->keep('CREDIT', 'COMPLETED', 450, $this->inPeriod(2));
        $this->keep('REFUND', 'FAILED', 300, $this->inPeriod(3), ['charge_id' => 'txn_the_charge_given_back']);

        $page = $this->read();

        $this->assertSame([
            [$refund['id'], 'refund', 'txn_the_charge_given_back', 600, 'USD', null, $this->inPeriod(1)->getTimestamp()],
            [$credit['id'], 'refund', null, 450, 'USD', null, $this->inPeriod(2)->getTimestamp()],
        ], $this->rows($page), 'A failed refund gave nothing back.');
    }

    /**
     * A transaction of a type it does not know is not reported and a warning names the type.
     */
    public function test_a_transaction_of_a_type_it_does_not_know_is_not_reported_and_a_warning_names_the_type(): void
    {
        $this->keep('PAYOUT_REVERSAL', 'COMPLETED', 1_000, $this->inPeriod(1));
        $known = $this->keep('CHARGE', 'COMPLETED', 1_000, $this->inPeriod(2));

        $page = $this->read();

        $this->assertSame([$known['id']], array_map(static fn (PaymentTransaction $transaction): string => $transaction->providerReference, $page->transactions));
        $warnings = $this->warnings();
        $this->assertCount(1, $warnings);
        $this->assertSame(['types' => ['PAYOUT_REVERSAL']], $warnings[0]['context']);
    }

    /**
     * A transaction the gateway lists outside the period is dropped.
     */
    public function test_a_transaction_the_gateway_lists_outside_the_period_is_dropped(): void
    {
        $period = $this->period();
        $this->harness->gateway->searchDatesIgnored = true;
        $this->keep('CHARGE', 'COMPLETED', 100, $period->from->modify('-1 second'));
        $atStart = $this->keep('CHARGE', 'COMPLETED', 200, $period->from);
        $this->keep('CHARGE', 'COMPLETED', 300, $period->until);

        $page = $this->read();

        $this->assertSame([$atStart['id']], array_map(static fn (PaymentTransaction $transaction): string => $transaction->providerReference, $page->transactions), 'From the period\'s start, up to but not including its end.');
    }

    /**
     * A record not of its shape is nonsense.
     */
    public function test_a_record_not_of_its_shape_is_nonsense(): void
    {
        $this->keep('CHARGE', 'SETTLING', 1_000, $this->inPeriod(1));

        $this->expectException(PluginNonsense::class);

        $this->harness->plugin()->listTransactions($this->period());
    }

    /**
     * A period that ended within seven days is refused unavailable without calling the gateway.
     */
    public function test_a_period_that_ended_within_seven_days_is_refused_unavailable_without_calling_the_gateway(): void
    {
        $until = $this->harness->clock->now()->modify('-'.(TransactionReading::SETTLED_AFTER_SECONDS - 60).' seconds');

        $page = $this->harness->plugin()->listTransactions(new PaymentPeriodRequest($until->modify('-1 day'), $until));

        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertSame(RefusalCode::Unavailable, $page->code);
        $this->assertStringContainsString('settled', $page->message);
        $this->assertSame([], $this->harness->gateway->requests());
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function cursorsItDidNotGive(): iterable
    {
        yield 'words' => ['elsewhere'];
        yield 'a page with no count' => ['2'];
        yield 'the first page' => ['1:5'];
        yield 'nothing' => ['0:0'];
        yield 'none read before' => ['2:0'];
        yield 'past the last page' => ['1000000:5'];
        yield 'a leading zero' => ['02:5'];
    }

    /**
     * A cursor it did not give is refused without calling the gateway.
     */
    #[DataProvider('cursorsItDidNotGive')]
    public function test_a_cursor_it_did_not_give_is_refused_without_calling_the_gateway(string $cursor): void
    {
        $period = $this->period();

        $page = $this->harness->plugin()->listTransactions(new PaymentPeriodRequest($period->from, $period->until, new PaymentPageRequest($cursor)));

        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertSame(RefusalCode::InvalidArgument, $page->code);
        $this->assertSame([], $this->harness->gateway->requests());
    }

    /**
     * @return iterable<string, array{0: int, 1: RefusalCode}>
     */
    public static function refusals(): iterable
    {
        yield 'a key refused' => [401, RefusalCode::SettingsNeeded];
        yield 'a key not allowed' => [403, RefusalCode::SettingsNeeded];
        yield 'over the rate' => [429, RefusalCode::Unavailable];
        yield 'failing on its side' => [503, RefusalCode::Unavailable];
        yield 'any other refusal' => [422, RefusalCode::Unavailable];
    }

    /**
     * The gateway's refusal is answered with its code.
     */
    #[DataProvider('refusals')]
    public function test_the_gateway_s_refusal_is_answered_with_its_code(int $status, RefusalCode $code): void
    {
        $this->harness->gateway->failNext('GET /v1/transactions', $status, 'refused_for_the_test');

        $page = $this->harness->plugin()->listTransactions($this->period());

        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertSame($code, $page->code);
        if ($code === RefusalCode::SettingsNeeded) {
            $this->assertStringContainsString('live secret key in the plugin\'s settings', $page->message);
        } else {
            $this->assertStringContainsString('refused_for_the_test', $page->devMessage);
        }
    }

    /**
     * Settings without a key need an admin and the gateway is not called.
     */
    public function test_settings_without_a_key_need_an_admin_and_the_gateway_is_not_called(): void
    {
        $page = $this->harness->plugin(['secretKey' => null])->listTransactions($this->period());

        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertSame(RefusalCode::SettingsNeeded, $page->code);
        $this->assertSame([], $this->harness->gateway->requests());
    }

    /**
     * No payer's name email or card reaches the value or the log.
     */
    public function test_no_payer_s_name_email_or_card_reaches_the_value_or_the_log(): void
    {
        $this->keep('CHARGE', 'COMPLETED', 1_000, $this->inPeriod(1));
        $this->keep('REFUND', 'COMPLETED', 400, $this->inPeriod(2), ['charge_id' => 'txn_a_charge']);
        $this->keep('CHARGE', 'PENDING', 500, $this->inPeriod(3));
        $this->keep('MYSTERY', 'COMPLETED', 500, $this->inPeriod(4));

        $page = $this->read();

        $value = serialize($page);
        $logged = json_encode($this->harness->log->entries(), JSON_THROW_ON_ERROR);
        foreach (self::PAYER as $detail) {
            $this->assertStringNotContainsString($detail, $value.$logged);
        }
        foreach ($page->transactions as $transaction) {
            $this->assertStringNotContainsString($transaction->providerReference, $logged, 'The log names no id.');
        }
        $this->assertStringNotContainsString('1000', $logged, 'The log names no amount.');
        $this->assertStringNotContainsString('4242', $value.$logged);
        $this->assertCount(2, $page->transactions);
    }

    /**
     * Read the first page of the period, which must be a page.
     */
    private function read(): PaymentTransactionPage
    {
        $page = $this->harness->plugin()->listTransactions($this->period());
        $this->assertInstanceOf(PaymentTransactionPage::class, $page);

        return $page;
    }

    /**
     * Read the period from its first page to its last, at most ten pages.
     *
     * @param  int  $limit  The most transactions asked for a page.
     * @return array{0: list<PaymentTransaction>, 1: list<?string>} What was read, and the cursor each page gave.
     */
    private function readAll(int $limit): array
    {
        $period = $this->period();
        $read = [];
        $cursors = [];
        $cursor = null;
        do {
            $page = $this->harness->plugin()->listTransactions(new PaymentPeriodRequest($period->from, $period->until, new PaymentPageRequest($cursor, $limit)));
            $this->assertInstanceOf(PaymentTransactionPage::class, $page);
            $this->assertLessThanOrEqual($limit, count($page->transactions), 'No page reports more than the limit.');
            array_push($read, ...$page->transactions);
            $cursors[] = $cursor = $page->nextCursor;
        } while ($cursor !== null && count($cursors) < 10);

        return [$read, $cursors];
    }

    /**
     * A period that ended long enough ago to be read: the day ten days before now.
     */
    private function period(): PaymentPeriodRequest
    {
        $until = $this->harness->clock->now()->modify('-10 days');

        return new PaymentPeriodRequest($until->modify('-1 day'), $until);
    }

    /**
     * A moment inside the period, minutes after its start.
     *
     * @param  int  $minutes  How many minutes after its start.
     */
    private function inPeriod(int $minutes): \DateTimeImmutable
    {
        return $this->period()->from->modify('+'.$minutes.' minutes');
    }

    /**
     * Keep a transaction at the gateway, made at a moment, with the payer's details its method carries.
     *
     * @param  string  $type  Its type.
     * @param  string  $status  Its status.
     * @param  int  $amount  Its amount, in cents.
     * @param  \DateTimeImmutable  $created  When it was made.
     * @param  array<string, mixed>  $more  Its other fields.
     * @return array<string, mixed>
     */
    private function keep(string $type, string $status, int $amount, \DateTimeImmutable $created, array $more = []): array
    {
        return $this->harness->gateway->keep([
            'type' => $type,
            'status' => $status,
            'amount' => $amount,
            'currency' => 'USD',
            'auto_capture' => true,
            'account_id' => RecordedGateway::ACCOUNT_ID,
            'created' => self::moment($created),
            'modified' => self::moment($created),
            'method' => ['type' => 'card', 'number' => self::PAYER['number'], 'name' => self::PAYER['name'], 'email' => self::PAYER['email']],
            ...$more,
        ]);
    }

    /**
     * A moment as the gateway writes one.
     *
     * @param  \DateTimeImmutable  $moment  The moment.
     */
    private static function moment(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * What a page reports, each transaction as its fields.
     *
     * @param  PaymentTransactionPage  $page  The page.
     * @return list<array{0: string, 1: string, 2: ?string, 3: int, 4: string, 5: ?string, 6: int}>
     */
    private function rows(PaymentTransactionPage $page): array
    {
        return array_map(static fn (PaymentTransaction $transaction): array => [
            $transaction->providerReference,
            $transaction->type->value,
            $transaction->chargeProviderReference,
            $transaction->amount->amount,
            $transaction->amount->currency,
            $transaction->referenceId,
            $transaction->at->getTimestamp(),
        ], $page->transactions);
    }

    /**
     * The warnings logged.
     *
     * @return list<array{level: string, message: string, context: array<string, mixed>}>
     */
    private function warnings(): array
    {
        return array_values(array_filter($this->harness->log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning'));
    }
}
