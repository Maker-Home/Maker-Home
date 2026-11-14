<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\PaymentAdoptableMethod;
use App\Contracts\Capabilities\PaymentCaptureRequest;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutHosts;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentMethodPage;
use App\Contracts\Capabilities\PaymentOutsidePage;
use App\Contracts\Capabilities\PaymentPresentation;
use App\Contracts\Capabilities\PaymentProvider;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\Capabilities\PaymentSavedMethod;
use App\Contracts\Capabilities\PaymentSettlement;
use App\Contracts\Capabilities\PaymentSettlementPage;
use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\ProviderNonsense;
use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Enums\EnvironmentName;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentDisputeStatus;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentMethodKind;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentProviderAbility;
use App\Enums\Integrations\PaymentReportKind;
use App\Enums\Integrations\SubscriptionReportKind;
use App\Providers\IntegrationsServiceProvider;
use App\Services\Integrations\ProviderFolders;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The payment contract's values (docs/design.md section 8.2, PAY-1, PAY-3, INT-4): what each holds is of
 * its shape, a card number is in none of them, an outcome carries a reason exactly when it failed, and a
 * checkout page is asked to allow no host its provider's manifest does not name. The capability has its
 * contract, its version and its abilities; a provider may be handed the two report seams; and the
 * development providers are read on a developer's machine and by the browser stage alone.
 */
final class PaymentContractValuesTest extends TestCase
{
    public function test_the_capability_has_its_contract_its_version_and_its_abilities_and_no_provider_is_handed_the_report_seams(): void
    {
        $this->assertSame(PaymentProvider::class, Capability::PaymentProvider->contract());
        $this->assertSame(PaymentProvider::VERSION, Capability::PaymentProvider->contractVersion());
        $this->assertSame(PaymentProviderAbility::cases(), Capability::PaymentProvider->abilities());
        $this->assertNotContains(PaymentReports::class, ProviderFolders::SERVICES, 'A provider answers its reports, and is never handed the core\'s taker of them.');
        $this->assertNotContains(SubscriptionReports::class, ProviderFolders::SERVICES);
        foreach (PaymentProviderAbility::cases() as $ability) {
            $interface = $ability->interface();
            $this->assertTrue($interface === null || interface_exists($interface), "{$ability->value} names an interface there is.");
        }
    }

    /**
     * A card's number as a text might hide it, each with how.
     *
     * @return array<string, array{0: string}>
     */
    public static function hiddenCardNumbers(): array
    {
        return [
            'whole' => ['4242424242424242'],
            'in dashes inside words' => ['card 4111-1111-1111-1111 here'],
            'after an underscore' => ['tok_4111 1111 1111 1111'],
            'with its security code after it' => ['4111111111111111 123'],
            'with its expiry after it' => ['4111111111111111 12/27'],
            'beside an order\'s number' => ['order 12 4111111111111111'],
            'in dots' => ['4111.1111.1111.1111'],
            'in slashes' => ['4111/1111/1111/1111'],
            'in underscores' => ['4111_1111_1111_1111'],
            'in tabs' => ["4111\t1111\t1111\t1111"],
            'in no-break spaces' => ["4111\u{00A0}1111\u{00A0}1111\u{00A0}1111"],
            'in full-width digits' => ["\u{FF14}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}"],
            'an American Express number' => ['3782 822463 10005'],
        ];
    }

    #[DataProvider('hiddenCardNumbers')]
    public function test_a_card_number_is_found_wherever_it_sits_and_whatever_splits_it(string $text): void
    {
        $this->assertTrue(PaymentCardDigits::holdsCardNumber($text));
    }

    public function test_an_ordinary_numeric_id_a_timestamp_and_a_run_inside_letters_are_not_card_numbers(): void
    {
        $this->assertFalse(PaymentCardDigits::holdsCardNumber('4242424242424241'), 'A run that fails the Luhn check is no card number.');
        $this->assertFalse(PaymentCardDigits::holdsCardNumber('42424242424242424242'), 'A run longer than any card number is an id.');
        $this->assertFalse(PaymentCardDigits::holdsCardNumber('pm4242424242424242x'), 'A run inside letters is part of an id.');
        $this->assertFalse(PaymentCardDigits::holdsCardNumber('1700000000004'), 'A millisecond timestamp that passes the Luhn check is no card number.');
        $this->assertFalse(PaymentCardDigits::holdsCardNumber('7302918475612027'), 'A sixteen-digit id that passes the Luhn check, with no card network\'s first digits, is no card number.');
        $this->assertFalse(PaymentCardDigits::holdsCardNumber('2024-01-15 10:30:00'));
        $this->assertTrue(PaymentFields::isProviderReference('7302918475612027'), 'A provider\'s numeric id is its id.');
        $this->assertFalse(PaymentCardDigits::anyHoldsCardNumber(['testOutcome' => 'succeeded', 'last' => '4242', 'at' => 1700000000004]));
    }

    public function test_an_entry_is_read_whole_joined_across_its_items_and_keys_and_holds_nothing_unreadable(): void
    {
        $this->assertTrue(PaymentCardDigits::anyHoldsCardNumber(['outer' => ['inner' => '5555 5555 5555 4444']]));
        $this->assertTrue(PaymentCardDigits::anyHoldsCardNumber(['parts' => ['4111', '1111', '1111', '1111']]), 'A number split over the items of a list is joined.');
        $this->assertTrue(PaymentCardDigits::anyHoldsCardNumber(['first' => '4111 1111', 'second' => '1111 1111']), 'A number split over two keys is joined.');
        $this->assertTrue(PaymentCardDigits::anyHoldsCardNumber(['number' => 4111111111111111]));
        $this->assertTrue(PaymentCardDigits::anyHoldsCardNumber(['4111111111111111' => 'a key']));
        $this->assertTrue(PaymentCardDigits::anyHoldsCardNumber(['number' => 4111111111111111.0]), 'A number with a fraction cannot be read, and counts as holding one.');
        $this->assertTrue(PaymentCardDigits::anyHoldsCardNumber(['number' => new \ArrayObject(['4111111111111111'])]), 'An object cannot be read, and counts as holding one.');
        $this->assertFalse(PaymentCardDigits::isPlain(['number' => 1.5]));
        $this->assertTrue(PaymentCardDigits::isPlain(['a' => 'text', 'b' => 2, 'c' => true, 'd' => null, 'e' => ['f' => ['g']]]));
        $this->expectException(\InvalidArgumentException::class);
        new PaymentCheckoutCompletion('checkout-reference-1', 'checkout-key-0001', new Money(500, 'USD'), false, 'Dues', ['amount' => 5.0]);
    }

    /**
     * Values a provider might answer that break the contract, each with what it breaks.
     *
     * @return array<string, array{0: \Closure(): object}>
     */
    public static function nonsense(): array
    {
        $at = new \DateTimeImmutable('@1800000000');
        $money = new Money(100, 'USD');
        $method = new PaymentSavedMethod('tok-1', PaymentMethodKind::Card);
        $reference = 'charge-reference-1';

        return [
            'a token that is a card number' => [static fn (): object => new PaymentSavedMethod('4242424242424242', PaymentMethodKind::Card)],
            'a hint of more than four digits' => [static fn (): object => new PaymentSavedMethod('tok-1', PaymentMethodKind::Card, 'Network', '42424')],
            'a hint with a line feed after it' => [static fn (): object => new PaymentSavedMethod('tok-1', PaymentMethodKind::Card, 'Network', "4242\n")],
            'an expiry month with no year' => [static fn (): object => new PaymentSavedMethod('tok-1', PaymentMethodKind::Card, null, null, 12)],
            'a charge under a counter' => [static fn (): object => new PaymentCharge('17', null, PaymentOutcome::Pending, null, $money, $at)],
            'a reference with a line feed after it' => [static fn (): object => new PaymentCharge($reference."\n", null, PaymentOutcome::Pending, null, $money, $at)],
            'a failed charge with no reason' => [static fn (): object => new PaymentCharge($reference, null, PaymentOutcome::Failed, null, $money, $at)],
            'a reason for a charge that succeeded' => [static fn (): object => new PaymentCharge($reference, 'ch-1', PaymentOutcome::Succeeded, PaymentFailureReason::NeverWorks, $money, $at)],
            'a charge that succeeded with no id' => [static fn (): object => new PaymentCharge($reference, null, PaymentOutcome::Succeeded, null, $money, $at)],
            'a failed authorization not captured' => [static fn (): object => new PaymentCharge($reference, null, PaymentOutcome::Failed, PaymentFailureReason::TryAgainLater, $money, $at, false)],
            'a hold let go that was taken' => [static fn (): object => new PaymentCharge($reference, 'ch-1', PaymentOutcome::Succeeded, null, $money, $at, true, null, true)],
            'words that carry a card number' => [static fn (): object => new PaymentCharge($reference, 'ch-1', PaymentOutcome::Succeeded, null, $money, $at, true, 'paid with 4242424242424242')],
            'a completed checkout that did nothing and says nothing' => [static fn (): object => new PaymentCheckoutOutcome(null)],
            'a redirect to a plain address' => [static fn (): object => PaymentPresentation::redirect('http://pay.example/checkout')],
            'a redirect with a backslash in its host' => [static fn (): object => PaymentPresentation::redirect('https://pay.example\\@other.example/checkout')],
            'a script from a host it does not name' => [static fn (): object => PaymentPresentation::fields(['https://other.example/fields.js'], new PaymentCheckoutHosts(['fields.example']))],
            'a host with a scheme' => [static fn (): object => new PaymentCheckoutHosts(['https://fields.example'])],
            'a host with a line feed after it' => [static fn (): object => new PaymentCheckoutHosts(["js.pay.example\n"])],
            'settings that carry a card number' => [static fn (): object => PaymentPresentation::fields([], new PaymentCheckoutHosts, ['card' => '4242424242424242'])],
            'settings that carry a number with a fraction' => [static fn (): object => PaymentPresentation::fields([], new PaymentCheckoutHosts, self::untyped(['amount' => 4111111111111111.0]))],
            'settings that are too many' => [static fn (): object => PaymentPresentation::fields([], new PaymentCheckoutHosts, array_fill_keys(array_map(static fn (int $index): string => 'setting'.$index, range(1, PaymentPresentation::MAX_SETTINGS + 1)), true))],
            'a setting too long' => [static fn (): object => PaymentPresentation::fields([], new PaymentCheckoutHosts, ['long' => str_repeat('a', PaymentPresentation::SETTING_MAX_LENGTH + 1)])],
            'a refund report that names no charge' => [static fn (): object => new PaymentReport(PaymentReportKind::Refund, 're-1', $at, null, null, PaymentOutcome::Succeeded)],
            'a charge report that does not say where it stands' => [static fn (): object => new PaymentReport(PaymentReportKind::Charge, 'ch-1', $at)],
            'a method report that carries no method' => [static fn (): object => new PaymentReport(PaymentReportKind::MethodUpdated, 'tok-1', $at)],
            'a dispute that does not say where it stands' => [static fn (): object => new PaymentReport(PaymentReportKind::Dispute, 'dp-1', $at, null, 'ch-1')],
            'a charge report with a dispute\'s standing' => [static fn (): object => new PaymentReport(PaymentReportKind::Charge, 'ch-1', $at, null, null, PaymentOutcome::Succeeded, null, null, null, PaymentDisputeStatus::Won)],
            'a subscription payment that names no payment' => [static fn (): object => new SubscriptionReport(SubscriptionReportKind::PaymentReceived, 'sub-1', $at)],
            'a payout that does not add up' => [static fn (): object => new PaymentSettlement('po-1', $at, new Money(1000, 'USD'), new Money(30, 'USD'), new Money(980, 'USD'))],
            'a payout whose refunds are in another currency' => [static fn (): object => new PaymentSettlement('po-1', $at, new Money(1000, 'USD'), new Money(30, 'USD'), new Money(570, 'USD'), [], new Money(400, 'EUR'))],
            'a page of raw rows' => [static fn (): object => new PaymentMethodPage(self::untyped([['card' => 'a customer record']]), null)],
            'a page of another value' => [static fn (): object => new PaymentSettlementPage(self::untyped([$method]), null)],
            'a page whose cursor is a line' => [static fn (): object => new PaymentOutsidePage([], "next\npage")],
            'a processed call that answers something other than a report' => [static fn (): object => new ProcessedCall('It reports.', self::untyped([$method]))],
        ];
    }

    /**
     * A value as a provider might hand it, whatever its types claim.
     *
     * @param  array<array-key, mixed>  $value  The value.
     */
    private static function untyped(array $value): mixed
    {
        return $value;
    }

    /**
     * @param  \Closure(): object  $make  Makes the value.
     */
    #[DataProvider('nonsense')]
    public function test_a_value_that_breaks_the_contract_is_nonsense(\Closure $make): void
    {
        $this->expectException(ProviderNonsense::class);

        $make();
    }

    public function test_values_of_their_shape_are_held_as_given(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $year = (int) $at->format('Y') + 3;
        $method = new PaymentSavedMethod('pm_1Nabc', PaymentMethodKind::Card, 'Network', '4242', 12, $year);
        $report = new PaymentReport(PaymentReportKind::MethodUpdated, 'pm_1Nabc', $at, null, null, null, null, null, $method);
        $dispute = new PaymentReport(PaymentReportKind::Dispute, 'dp_1', $at, null, 'ch_1', null, null, new Money(1800, 'USD'), null, PaymentDisputeStatus::Lost);
        $hosts = new PaymentCheckoutHosts(['*.fields.example'], ['frame.fields.example']);
        $payout = new PaymentSettlement('po_1', $at, new Money(1000, 'USD'), new Money(30, 'USD'), new Money(-430, 'USD'), ['ch_1'], new Money(1500, 'USD'), new Money(100, 'USD'));

        $this->assertSame(['pm_1Nabc', '4242', $year], [$method->token, $method->lastFour, $method->expiryYear]);
        $this->assertStringNotContainsString('pm_1Nabc', print_r($method, true), 'A dump hides the token.');
        $this->assertSame($method, $report->method);
        $this->assertSame(PaymentDisputeStatus::Lost, $dispute->disputeStatus);
        $this->assertSame(-430, $payout->net->amount, 'A payout that carries more refunds than charges comes to less than nothing.');
        $this->assertTrue((new PaymentCheckoutHosts(['a.fields.example'], ['frame.fields.example']))->within($hosts), 'A wildcard covers a host under it.');
        $this->assertFalse((new PaymentCheckoutHosts(['fields.example']))->within($hosts), 'A wildcard does not cover the name it stands under.');
        $this->assertFalse((new PaymentCheckoutHosts([], [], ['frame.fields.example']))->within($hosts), 'A host is allowed only under the directive that names it.');
        $this->assertSame('https://a.fields.example/v1.js', PaymentPresentation::fields(['https://a.fields.example/v1.js'], $hosts)->scripts[0]);
        $this->assertSame([2, '2'], [count((new PaymentMethodPage([new PaymentAdoptableMethod($method, 'cus_1'), new PaymentAdoptableMethod($method, 'cus_2')], '2'))->methods), '2']);
    }

    public function test_no_dump_log_or_json_of_a_value_shows_a_method_s_token(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $token = 'pm_secretToken42';
        $method = new PaymentSavedMethod($token, PaymentMethodKind::Card, 'Network', '4242');
        $values = [
            'method' => $method,
            'request' => new PaymentChargeRequest('charge-reference-1', 'charge-key-000001', $token, new Money(1800, 'USD'), 'Dues'),
            'updated' => new PaymentReport(PaymentReportKind::MethodUpdated, $token, $at, null, null, null, null, null, $method),
            'removed' => new PaymentReport(PaymentReportKind::MethodRemoved, $token, $at),
        ];
        $record = new LogRecord(new \DateTimeImmutable('@1800000000'), 'test', Level::Info, 'A payment value', $values);

        foreach (['line' => (new LineFormatter)->format($record), 'json' => (new JsonFormatter)->format($record), 'encoded' => (string) json_encode($values), 'dumped' => print_r($values, true)] as $how => $written) {
            $this->assertStringNotContainsString($token, $written, "The {$how} form shows no token.");
            $this->assertStringContainsString('(hidden)', $written);
        }
    }

    public function test_a_request_the_core_builds_is_refused_when_it_is_not_of_its_shape(): void
    {
        $money = new Money(500, 'USD');
        $reference = 'refund-reference-1';
        $key = 'refund-key-0000001';
        $charge = 'charge-reference-1';
        $refusals = 0;
        foreach ([
            static fn (): object => new PaymentCheckoutRequest('ref 1 with a space', $key, $money, false, 'Dues'),
            static fn (): object => new PaymentCheckoutRequest('17', $key, $money, false, 'Dues'),
            static fn (): object => new PaymentCheckoutRequest('12345678901234567890', $key, $money, false, 'Dues'),
            static fn (): object => new PaymentCheckoutRequest('short-1', $key, $money, false, 'Dues'),
            static fn (): object => new PaymentCheckoutRequest($charge, $key, new Money(0, 'USD'), false, 'Dues'),
            static fn (): object => new PaymentCheckoutRequest($charge, $key, $money, false, 'Dues', 'https://frontend.example/checkout/return'),
            static fn (): object => new PaymentCheckoutRequest($charge, $key, $money, false, 'Dues', 'https://frontend.example/checkout/return', 'https://frontend.example/checkout/cancel', 'short'),
            static fn (): object => new PaymentCheckoutRequest($charge, $key, $money, false, 'Dues', 'https://frontend.example/checkout/return', 'https://frontend.example/checkout/cancel', str_repeat('s', 20)."\n"),
            static fn (): object => new PaymentRefundRequest($reference, $key, $charge, 'ch-1', new Money(600, 'USD'), $money),
            static fn (): object => new PaymentRefundRequest($reference, $key, $charge, 'ch-1', new Money(100, 'EUR'), $money),
            static fn (): object => new PaymentCaptureRequest($charge, $key, 'hold-1', new Money(600, 'USD'), $money),
            static fn (): object => new PaymentCaptureRequest($charge, $key, 'hold-1', new Money(100, 'EUR'), $money),
            static fn (): object => new PaymentCheckoutCompletion($charge, $key, $money, false, 'Dues', ['entry' => new \ArrayObject]),
            static fn (): object => new PaymentCheckoutCompletion($charge, $key, $money, false, 'Dues', [], "checkout\n"),
        ] as $make) {
            try {
                $make();
            } catch (\InvalidArgumentException) {
                $refusals++;
            }
        }

        $this->assertSame(14, $refusals);
        $this->assertTrue((new PaymentRefundRequest($reference, $key, $charge, 'ch-1', new Money(100, 'USD'), $money))->isPartial());
        $this->assertFalse((new PaymentRefundRequest($reference, $key, $charge, 'ch-1', $money, $money))->isPartial());
        $this->assertSame(500, (new PaymentCaptureRequest($charge, $key, 'hold-1', $money, $money))->held->amount);
        $this->assertSame('co_1', (new PaymentCheckoutCompletion($charge, $key, $money, false, 'Dues', ['checkout' => 'co_1'], 'co_1'))->providerReference);
        $this->assertTrue((new PaymentCheckoutRequest($charge, $key, new Money(0, 'USD'), true, 'Save'))->amount->amount === 0, 'A checkout that only saves charges nothing.');
    }

    public function test_the_development_providers_are_read_on_a_developers_machine_and_by_the_stage_and_never_by_a_suite_or_production(): void
    {
        $this->assertTrue(IntegrationsServiceProvider::readsDevelopmentProviders(EnvironmentName::Local, false, false));
        $this->assertTrue(IntegrationsServiceProvider::readsDevelopmentProviders(EnvironmentName::Testing, true, false), 'The stage\'s server serves requests.');
        $this->assertTrue(IntegrationsServiceProvider::readsDevelopmentProviders(EnvironmentName::Testing, false, true), 'The stage\'s worker carries what it ordered.');
        $this->assertFalse(IntegrationsServiceProvider::readsDevelopmentProviders(EnvironmentName::Testing, false, false), 'A PHPUnit run is neither.');
        $this->assertFalse(IntegrationsServiceProvider::readsDevelopmentProviders(EnvironmentName::Production, true, true));
    }
}
