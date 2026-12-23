<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\ExternalPayment;
use App\Contracts\Capabilities\ExternalPaymentPage;
use App\Contracts\Capabilities\ListedPaymentMethod;
use App\Contracts\Capabilities\PaymentCaptureRequest;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutHosts;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutResult;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PaymentMethodPage;
use App\Contracts\Capabilities\PaymentPresentation;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\Capabilities\PaymentSettlement;
use App\Contracts\Capabilities\PaymentSettlementPage;
use App\Contracts\Capabilities\PaymentSubscriptionPayment;
use App\Contracts\Capabilities\PaymentSubscriptionPaymentPage;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\SavedPaymentMethod;
use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Contracts\Capabilities\WebhookResult;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\EnvironmentName;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentMethodType;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Integrations\PaymentStatus;
use App\Enums\Integrations\SubscriptionReportType;
use App\Providers\IntegrationsServiceProvider;
use App\Services\Integrations\PluginFolders;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;
use App\Support\PublicId;
use App\Support\Refusal;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The payment contract's values (`docs/requirements/payments.md`, PAY-1, PAY-3, INT-4): what each holds is of
 * its shape, a card number is in none of them, an outcome carries a reason exactly when it failed, and a
 * checkout page is asked to allow no host its plugin's manifest does not name. The capability has its
 * contract, its version and its abilities; no plugin is handed either of the two report contracts;
 * and the development plugins are read on a developer's machine and by the browser stage alone.
 */
final class PaymentContractValuesTest extends TestCase
{
    public function test_the_capability_has_its_contract_its_version_and_its_abilities_and_no_plugin_is_handed_the_report_seams(): void
    {
        $this->assertSame(PaymentInterface::class, Capability::PaymentInterface->contract());
        $this->assertSame(PaymentInterface::VERSION, Capability::PaymentInterface->contractVersion());
        $this->assertSame(PaymentAbility::cases(), Capability::PaymentInterface->abilities());
        $this->assertNotContains(PaymentReports::class, PluginFolders::SERVICES, 'A plugin answers its reports, and is never handed the core\'s taker of them.');
        $this->assertNotContains(SubscriptionReports::class, PluginFolders::SERVICES);
        foreach (PaymentAbility::cases() as $ability) {
            $interface = $ability->interface();
            $this->assertTrue($interface === null || interface_exists($interface), "{$ability->value} names a PHP interface there is.");
        }
    }

    /**
     * A card's number as any text might hide it, each with how: found in either reading.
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
            'an American Express number in its grouping' => ['3782 822463 10005'],
            'a Diners number in its grouping' => ['3056 930902 5904'],
            'nineteen digits in four fours and three' => ['4000 1234 1234 1235 005'],
            'in single digits' => ['4 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1'],
            'a twelve-digit Maestro number' => ['501800000009'],
            'a twelve-digit Maestro number of another range' => ['679900000002'],
        ];
    }

    #[DataProvider('hiddenCardNumbers')]
    public function test_a_card_number_is_found_in_either_reading_wherever_it_sits_and_whatever_splits_it(string $text): void
    {
        $this->assertTrue(PaymentCardDigits::otherText()->holds($text), 'Other text.');
        $this->assertTrue(PaymentCardDigits::payerEntry()->holds($text), 'A payer\'s entry.');
        $this->assertTrue(PaymentCardDigits::payerEntry()->anyHolds(['value' => $text]), 'A payer\'s entry, as a structure.');
    }

    /**
     * A card's number written as a payer's browser might send it on, which only the strict reading of a
     * payer's entry finds: in any other text each is part of an id.
     *
     * @return array<string, array{0: string}>
     */
    public static function cardNumbersInAnEntry(): array
    {
        return [
            'against a word before it' => ['Visa4111111111111111'],
            'in its grouping after a letter' => ['x4111 1111 1111 1111'],
            'inside track data' => ['%B4111111111111111^DOE/J^2712'],
            'with its security code run on' => ['4111111111111111123'],
            'with a digit run on before it' => ['04111111111111111'],
            'inside letters' => ['pm4242424242424242x'],
        ];
    }

    #[DataProvider('cardNumbersInAnEntry')]
    public function test_a_payers_entry_is_read_strictly_and_finds_a_number_any_other_text_reads_as_an_id(string $text): void
    {
        $this->assertTrue(PaymentCardDigits::payerEntry()->holds($text));
        $this->assertTrue(PaymentCardDigits::payerEntry()->anyHolds(['nonce' => $text]));
        $this->assertFalse(PaymentCardDigits::otherText()->holds($text), 'A payment company\'s own id or token is read by a card\'s groupings, and a run against a letter is part of it.');
    }

    /**
     * Ordinary text with several numbers side by side, none in a card's own grouping: never a card's
     * number, in either reading.
     *
     * @return array<string, array{0: string}>
     */
    public static function numbersSideBySide(): array
    {
        return [
            'an invoice number beside a date' => ['Invoice 50002 2026-11-14'],
            'a code beside a time' => ['code 51: 2026-11-14 03:00:02'],
            'two numeric values side by side' => ['4500 100204 882711'],
            'a date and a time' => ['2024-01-15 10:30:00'],
            'a short id beside a long one' => ['12 7302918475612027'],
        ];
    }

    #[DataProvider('numbersSideBySide')]
    public function test_numbers_side_by_side_out_of_a_cards_grouping_are_never_a_card_number(string $text): void
    {
        $this->assertFalse(PaymentCardDigits::otherText()->holds($text), 'Other text.');
        $this->assertFalse(PaymentCardDigits::payerEntry()->holds($text), 'A payer\'s entry.');
    }

    public function test_numeric_values_side_by_side_in_an_entry_and_in_settings_are_not_refused(): void
    {
        $entry = ['amount' => 4500, 'orderNumber' => '100204', 'customer' => '882711'];
        $this->assertFalse(PaymentCardDigits::payerEntry()->anyHolds($entry));
        $completion = new PaymentCheckoutCompletion('checkout-reference-1', 'checkout-key-0001', new Money(4500, 'USD'), false, 'Invoice 50002 2026-11-14', $entry);
        $this->assertSame($entry, $completion->entry);
        $this->assertFalse(PaymentCardDigits::otherText()->anyHolds($entry));
        $presentation = PaymentPresentation::fields(['https://fields.example/fields.js'], new PaymentCheckoutHosts(['fields.example']), ['invoice' => '50002', 'on' => '2026-11-14', 'at' => '03:00:02', 'amount' => 4500, 'customer' => '882711']);
        $this->assertSame('882711', $presentation->settings['customer']);
        $this->assertTrue(PaymentFields::isWords('Invoice 50002 2026-11-14'));
    }

    public function test_a_charge_request_for_an_invoice_and_a_taken_charges_own_detail_are_never_made_nonsense_by_the_check(): void
    {
        $request = new PaymentChargeRequest('charge-reference-1', 'charge-key-000001', 'tok-1', new Money(1800, 'USD'), 'Invoice 50002 2026-11-14');
        $this->assertSame('Invoice 50002 2026-11-14', $request->description);
        $this->assertFalse($request->recurring, 'A charge is not recurring unless it is said to be.');
        $this->assertTrue((new PaymentChargeRequest('charge-reference-2', 'charge-key-000002', 'tok-1', new Money(1800, 'USD'), 'Dues', true))->recurring);
        $charge = new PaymentCharge('charge-reference-1', 'ch_1', PaymentStatus::Succeeded, null, new Money(1800, 'USD'), new \DateTimeImmutable('@1800000000'), detail: 'code 51: 2026-11-14 03:00:02');
        $this->assertSame('code 51: 2026-11-14 03:00:02', $charge->detail);
    }

    public function test_an_ordinary_numeric_id_and_a_timestamp_are_not_card_numbers(): void
    {
        foreach ([PaymentCardDigits::otherText(), PaymentCardDigits::payerEntry()] as $reading) {
            $this->assertFalse($reading->holds('1700000000004'), 'A millisecond timestamp that passes the Luhn check is no card number.');
            $this->assertFalse($reading->holds('7302918475612027'), 'A sixteen-digit id that passes the Luhn check, with no card network\'s first digits, is no card number.');
            $this->assertFalse($reading->anyHolds(['testOutcome' => 'succeeded', 'last' => '4242', 'at' => 1700000000004]));
        }
        $this->assertFalse(PaymentCardDigits::otherText()->holds('4242424242424241'), 'A run that fails the Luhn check is no card number, read whole.');
        $this->assertFalse(PaymentCardDigits::otherText()->holds('42424242424242424242'), 'A run longer than any card number is an id, read whole.');
        $this->assertTrue(PaymentCardDigits::payerEntry()->holds('42424242424242424242'), 'In a payer\'s entry it is tried by its ends.');
        $this->assertTrue(PaymentFields::isProviderReference('7302918475612027'), 'A payment company\'s numeric id is its id.');
    }

    /**
     * Ids a payment company gave money it moved that read as a card's number, each with how.
     *
     * @return array<string, array{0: string}>
     */
    public static function numericMoneyIds(): array
    {
        return [
            'sixteen digits beginning 4' => ['4712345678901232'],
            'digits after a prefix' => ['ch_4000000000031676'],
            'digits in two groups' => ['60032-1794001184'],
        ];
    }

    #[DataProvider('numericMoneyIds')]
    public function test_the_id_a_company_gave_money_it_moved_is_its_id(string $id): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $money = new Money(1800, 'USD');
        $charge = new PaymentCharge('charge-reference-1', $id, PaymentStatus::Succeeded, null, $money, $at);
        $refund = new PaymentRefund('refund-reference-1', $id, PaymentStatus::Succeeded, null, $money, $at);
        $payout = new PaymentSettlement($id, $at, $money, new Money(30, 'USD'), new Money(1770, 'USD'), [$id]);
        $dispute = new PaymentReport(PaymentReportType::Dispute, $id, $at, null, $id, null, null, $money, null, PaymentDisputeState::Opened);
        $request = new PaymentRefundRequest('refund-reference-1', 'refund-key-0000001', 'charge-reference-1', $id, $money, $money);

        $this->assertSame([$id, $id, $id, $id, $id], [$charge->providerReference, $refund->providerReference, $payout->providerReference, $dispute->providerReference, $request->chargeProviderReference]);
    }

    public function test_a_token_and_a_checkouts_id_are_still_held_to_the_card_check(): void
    {
        $this->assertFalse(PaymentFields::isProviderReference('4712345678901232'), 'A checkout\'s id, a customer\'s, a cursor and a token are still held to the card check.');
        $this->expectException(PluginNonsense::class);
        new SavedPaymentMethod('4712345678901232', PaymentMethodType::Card);
    }

    public function test_a_currency_with_a_line_feed_after_it_is_no_amount_and_a_reference_holds_no_card_number(): void
    {
        $this->assertTrue(PaymentFields::isAmount(new Money(100, 'USD')));
        $this->assertFalse(PaymentFields::isAmount(new Money(100, "USD\n")));
        $this->assertFalse(PaymentFields::isReference('4111-1111-1111-1111'));
        $this->assertTrue(PaymentFields::isReference('charge-reference-1'));
    }

    public function test_an_address_is_https_or_http_on_a_localhost_name_alone(): void
    {
        $this->assertTrue(PaymentFields::isUrl('http://frontend.localhost:8191/x'), 'A name under localhost never leaves the machine.');
        $this->assertTrue(PaymentFields::isUrl('http://localhost/x'));
        $this->assertFalse(PaymentFields::isUrl('http://example.org/x'), 'Any other host is HTTPS.');
        $this->assertFalse(PaymentFields::isUrl('http://notlocalhost.example/x'));
        $this->assertFalse(PaymentFields::isUrl('http://evil.localhost.example/x'));
        $this->assertFalse(PaymentFields::isUrl('http://evil.example@localhost/x'), 'An address with credentials is refused on any host.');
        $this->assertTrue(PaymentFields::isUrl('http://LOCALHOST/x'), 'A host is read in any case.');
        $this->assertFalse(PaymentFields::isUrl('http://127.0.0.1/x'), 'A loopback address is not a localhost name.');
    }

    public function test_one_decider_answers_a_refusal_for_an_entry_that_holds_too_much_something_unreadable_or_a_card_number(): void
    {
        $refusals = [
            'too many values' => PaymentCheckoutCompletion::refusalOfEntry(array_fill_keys(array_map(static fn (int $index): string => 'value'.$index, range(1, PaymentCheckoutCompletion::MAX_ENTRIES + 1)), 'a')),
            'a client\'s number with a fraction' => PaymentCheckoutCompletion::refusalOfEntry(['amount' => 45.5]),
            'an object' => PaymentCheckoutCompletion::refusalOfEntry(['nonce' => new \ArrayObject]),
            'a card number against a word' => PaymentCheckoutCompletion::refusalOfEntry(['nonce' => 'Visa4111111111111111']),
            'track data' => PaymentCheckoutCompletion::refusalOfEntry(['track' => '%B4111111111111111^DOE/J^2712']),
            'a card number with its security code run on' => PaymentCheckoutCompletion::refusalOfEntry(['number' => '4111111111111111123']),
        ];
        foreach ($refusals as $what => $refusal) {
            $this->assertInstanceOf(Refusal::class, $refusal, $what);
            $this->assertSame(RefusalCode::InvalidArgument, $refusal->code, $what);
            $this->assertStringNotContainsString('4111', $refusal->message.$refusal->devMessage, 'A refusal never repeats the entry.');
        }
        $this->assertNull(PaymentCheckoutCompletion::refusalOfEntry(['amount' => 4500, 'orderNumber' => '100204', 'customer' => '882711', 'nonce' => 'cnon:single-use-token-abc']));
    }

    public function test_an_entry_is_read_whole_joined_across_its_items_and_keys_and_holds_nothing_unreadable(): void
    {
        $entry = PaymentCardDigits::payerEntry();
        $this->assertTrue($entry->anyHolds(['outer' => ['inner' => '5555 5555 5555 4444']]));
        $this->assertTrue($entry->anyHolds(['parts' => ['4111', '1111', '1111', '1111']]), 'A number split over the items of a list is joined.');
        $this->assertTrue($entry->anyHolds(['first' => '4111 1111', 'second' => '1111 1111']), 'A number split over two keys is joined.');
        $this->assertTrue($entry->anyHolds(['number' => 4111111111111111]));
        $this->assertTrue($entry->anyHolds(['4111111111111111' => 'a key']));
        $this->assertTrue($entry->anyHolds(['number' => 4111111111111111.0]), 'A number with a fraction cannot be read, and counts as holding one.');
        $this->assertTrue($entry->anyHolds(['number' => new \ArrayObject(['4111111111111111'])]), 'An object cannot be read, and counts as holding one.');
        $this->assertFalse(PaymentCardDigits::isPlain(['number' => 1.5]));
        $this->assertTrue(PaymentCardDigits::isPlain(['a' => 'text', 'b' => 2, 'c' => true, 'd' => null, 'e' => ['f' => ['g']]]));
        $this->expectException(\InvalidArgumentException::class);
        new PaymentCheckoutCompletion('checkout-reference-1', 'checkout-key-0001', new Money(500, 'USD'), false, 'Dues', ['amount' => 5.0]);
    }

    /**
     * Values a plugin might answer that break the contract, each with what it breaks.
     *
     * @return array<string, array{0: \Closure(): object}>
     */
    public static function nonsense(): array
    {
        $at = new \DateTimeImmutable('@1800000000');
        $money = new Money(100, 'USD');
        $method = new SavedPaymentMethod('tok-1', PaymentMethodType::Card);
        $reference = 'charge-reference-1';

        return [
            'a token that is a card number' => [static fn (): object => new SavedPaymentMethod('4242424242424242', PaymentMethodType::Card)],
            'a hint of more than four digits' => [static fn (): object => new SavedPaymentMethod('tok-1', PaymentMethodType::Card, 'Network', '42424')],
            'a hint with a line feed after it' => [static fn (): object => new SavedPaymentMethod('tok-1', PaymentMethodType::Card, 'Network', "4242\n")],
            'an expiry month with no year' => [static fn (): object => new SavedPaymentMethod('tok-1', PaymentMethodType::Card, null, null, 12)],
            'a charge under a counter' => [static fn (): object => new PaymentCharge('17', null, PaymentStatus::Pending, null, $money, $at)],
            'a reference with a line feed after it' => [static fn (): object => new PaymentCharge($reference."\n", null, PaymentStatus::Pending, null, $money, $at)],
            'a failed charge with no reason' => [static fn (): object => new PaymentCharge($reference, null, PaymentStatus::Failed, null, $money, $at)],
            'a reason for a charge that succeeded' => [static fn (): object => new PaymentCharge($reference, 'ch-1', PaymentStatus::Succeeded, PaymentFailureReason::NeverWorks, $money, $at)],
            'a charge that succeeded with no id' => [static fn (): object => new PaymentCharge($reference, null, PaymentStatus::Succeeded, null, $money, $at)],
            'a failed authorization not captured' => [static fn (): object => new PaymentCharge($reference, null, PaymentStatus::Failed, PaymentFailureReason::TryAgainLater, $money, $at, false)],
            'a hold let go that was taken' => [static fn (): object => new PaymentCharge($reference, 'ch-1', PaymentStatus::Succeeded, null, $money, $at, true, null, true)],
            'words that carry a card number' => [static fn (): object => new PaymentCharge($reference, 'ch-1', PaymentStatus::Succeeded, null, $money, $at, true, 'paid with 4242424242424242')],
            'a completed checkout that did nothing and says nothing' => [static fn (): object => new PaymentCheckoutResult(null)],
            'a redirect to a plain address' => [static fn (): object => PaymentPresentation::redirect('http://pay.example/checkout')],
            'a redirect with a backslash in its host' => [static fn (): object => PaymentPresentation::redirect('https://pay.example\\@other.example/checkout')],
            'a script from a host it does not name' => [static fn (): object => PaymentPresentation::fields(['https://other.example/fields.js'], new PaymentCheckoutHosts(['fields.example']))],
            'a nonce attribute that is not a data- name' => [static fn (): object => PaymentPresentation::fields([], new PaymentCheckoutHosts, [], [], 'onload')],
            'a nonce attribute that is data- alone' => [static fn (): object => PaymentPresentation::fields([], new PaymentCheckoutHosts, [], [], 'data-')],
            'a nonce attribute in capitals' => [static fn (): object => PaymentPresentation::fields([], new PaymentCheckoutHosts, [], [], 'data-CSP-nonce')],
            'a nonce attribute that closes its value' => [static fn (): object => PaymentPresentation::fields([], new PaymentCheckoutHosts, [], [], 'data-x="y" onload')],
            'a nonce attribute with a line feed after it' => [static fn (): object => PaymentPresentation::fields([], new PaymentCheckoutHosts, [], [], "data-csp-nonce\n")],
            'a nonce attribute too long' => [static fn (): object => PaymentPresentation::fields([], new PaymentCheckoutHosts, [], [], 'data-'.str_repeat('a', PaymentPresentation::NONCE_ATTRIBUTE_MAX_LENGTH - 4))],
            'a host with a scheme' => [static fn (): object => new PaymentCheckoutHosts(['https://fields.example'])],
            'a host with a line feed after it' => [static fn (): object => new PaymentCheckoutHosts(["js.pay.example\n"])],
            'settings that carry a card number' => [static fn (): object => PaymentPresentation::fields([], new PaymentCheckoutHosts, ['card' => '4242424242424242'])],
            'settings that carry a number with a fraction' => [static fn (): object => PaymentPresentation::fields([], new PaymentCheckoutHosts, self::untyped(['amount' => 4111111111111111.0]))],
            'settings that are too many' => [static fn (): object => PaymentPresentation::fields([], new PaymentCheckoutHosts, array_fill_keys(array_map(static fn (int $index): string => 'setting'.$index, range(1, PaymentPresentation::MAX_SETTINGS + 1)), true))],
            'a setting too long' => [static fn (): object => PaymentPresentation::fields([], new PaymentCheckoutHosts, ['long' => str_repeat('a', PaymentPresentation::SETTING_MAX_LENGTH + 1)])],
            'an integrity value for a script it does not load' => [static fn (): object => PaymentPresentation::fields(['https://fields.example/fields.js'], new PaymentCheckoutHosts(['fields.example']), [], ['https://fields.example/other.js' => 'sha384-'.str_repeat('A', 64)])],
            'an integrity value that is not a digest' => [static fn (): object => PaymentPresentation::fields(['https://fields.example/fields.js'], new PaymentCheckoutHosts(['fields.example']), [], ['https://fields.example/fields.js' => 'md5-'.str_repeat('A', PublicId::LENGTH)])],
            'an integrity value with a line feed after it' => [static fn (): object => PaymentPresentation::fields(['https://fields.example/fields.js'], new PaymentCheckoutHosts(['fields.example']), [], ['https://fields.example/fields.js' => 'sha384-'.str_repeat('A', 64)."\n"])],
            'a refund report that names no charge' => [static fn (): object => new PaymentReport(PaymentReportType::Refund, 're-1', $at, null, null, PaymentStatus::Succeeded)],
            'a charge report that does not say where it stands' => [static fn (): object => new PaymentReport(PaymentReportType::Charge, 'ch-1', $at)],
            'a method report that carries no method' => [static fn (): object => new PaymentReport(PaymentReportType::MethodUpdated, 'tok-1', $at)],
            'a dispute that does not say where it stands' => [static fn (): object => new PaymentReport(PaymentReportType::Dispute, 'dp-1', $at, null, 'ch-1')],
            'a charge report with a dispute\'s standing' => [static fn (): object => new PaymentReport(PaymentReportType::Charge, 'ch-1', $at, null, null, PaymentStatus::Succeeded, null, null, null, PaymentDisputeState::Won)],
            'a subscription payment that names no payment' => [static fn (): object => new SubscriptionReport(SubscriptionReportType::PaymentReceived, 'sub-1', $at)],
            'a subscription\'s payment of nothing' => [static fn (): object => new PaymentSubscriptionPayment('I-SUB0000001', 'PAYSUB1', new Money(0, 'USD'), $at)],
            'a subscription\'s payment below nothing' => [static fn (): object => new PaymentSubscriptionPayment('I-SUB0000001', 'PAYSUB1', new Money(-100, 'USD'), $at)],
            'a subscription\'s payment that names no subscription' => [static fn (): object => new PaymentSubscriptionPayment('', 'PAYSUB1', new Money(100, 'USD'), $at)],
            'a subscription\'s payment named by a card number' => [static fn (): object => new PaymentSubscriptionPayment('4111111111111111', 'PAYSUB1', new Money(100, 'USD'), $at)],
            'a subscription\'s payment that names no payment' => [static fn (): object => new PaymentSubscriptionPayment('I-SUB0000001', ' ', new Money(100, 'USD'), $at)],
            'a subscription\'s payer address that is a line' => [static fn (): object => new PaymentSubscriptionPayment('I-SUB0000001', 'PAYSUB1', new Money(100, 'USD'), $at, "payer@example.org\nBcc: other")],
            'a page of subscription payments that holds another value' => [static fn (): object => new PaymentSubscriptionPaymentPage(self::untyped([$method]), null)],
            'a page of subscription payments whose cursor is a line' => [static fn (): object => new PaymentSubscriptionPaymentPage([], "next\npage")],
            'a payout that does not add up' => [static fn (): object => new PaymentSettlement('po-1', $at, new Money(1000, 'USD'), new Money(30, 'USD'), new Money(980, 'USD'))],
            'a payout whose refunds are in another currency' => [static fn (): object => new PaymentSettlement('po-1', $at, new Money(1000, 'USD'), new Money(30, 'USD'), new Money(570, 'USD'), [], new Money(400, 'EUR'))],
            'a page of raw rows' => [static fn (): object => new PaymentMethodPage(self::untyped([['card' => 'a customer record']]), null)],
            'a page of another value' => [static fn (): object => new PaymentSettlementPage(self::untyped([$method]), null)],
            'a page whose cursor is a line' => [static fn (): object => new ExternalPaymentPage([], "next\npage")],
            'a donation of nothing' => [static fn (): object => self::makeExternalPayment($at, donation: new Money(0, 'USD'))],
            'a donation below nothing' => [static fn (): object => self::makeExternalPayment($at, donation: new Money(-100, 'USD'))],
            'a donation past what was taken' => [static fn (): object => self::makeExternalPayment($at, donation: new Money(2001, 'USD'))],
            'a donation in another currency' => [static fn (): object => self::makeExternalPayment($at, donation: new Money(500, 'EUR'))],
            'a donation given back with no donation' => [static fn (): object => self::makeExternalPayment($at, givenBack: new Money(500, 'USD'), givenBackDonation: new Money(100, 'USD'))],
            'a donation given back past the donation' => [static fn (): object => self::makeExternalPayment($at, givenBack: new Money(1000, 'USD'), donation: new Money(500, 'USD'), givenBackDonation: new Money(501, 'USD'))],
            'a donation given back past what was given back' => [static fn (): object => self::makeExternalPayment($at, givenBack: new Money(300, 'USD'), donation: new Money(500, 'USD'), givenBackDonation: new Money(301, 'USD'))],
            'a donation given back with nothing given back' => [static fn (): object => self::makeExternalPayment($at, donation: new Money(500, 'USD'), givenBackDonation: new Money(100, 'USD'))],
            'a donation given back in another currency' => [static fn (): object => self::makeExternalPayment($at, givenBack: new Money(500, 'USD'), donation: new Money(500, 'USD'), givenBackDonation: new Money(100, 'EUR'))],
            'a donation given back below nothing' => [static fn (): object => self::makeExternalPayment($at, givenBack: new Money(500, 'USD'), donation: new Money(500, 'USD'), givenBackDonation: new Money(-1, 'USD'))],
            'a payment changed before it was taken' => [static fn (): object => self::makeExternalPayment($at, changedAt: $at->modify('-1 second'))],
            'a processed call that answers something other than a report' => [static fn (): object => new WebhookResult('It reports.', self::untyped([$method]))],
            'a processed call whose summary carries a card number' => [static fn (): object => new WebhookResult('A charge to 4111 1111 1111 1111 succeeded.')],
            'a processed call that says nothing' => [static fn (): object => new WebhookResult('')],
            'a processed call whose summary runs past its length' => [static fn (): object => new WebhookResult(str_repeat('a', PaymentFields::WORDS_MAX_LENGTH + 1))],
        ];
    }

    /**
     * A payment taken outside of 20.00 at a moment, with what is given.
     *
     * @param  \DateTimeImmutable  $at  When it was taken.
     * @param  ?Money  $givenBack  What was given back of it.
     * @param  ?Money  $donation  What of it was a donation.
     * @param  ?Money  $givenBackDonation  What of the donation was given back.
     * @param  ?\DateTimeImmutable  $changedAt  When it last changed.
     */
    private static function makeExternalPayment(\DateTimeImmutable $at, ?Money $givenBack = null, ?Money $donation = null, ?Money $givenBackDonation = null, ?\DateTimeImmutable $changedAt = null): ExternalPayment
    {
        return new ExternalPayment('PAYOUTSIDE1', null, new Money(2000, 'USD'), null, $at, null, null, null, $givenBack, null, $donation, $givenBackDonation, $changedAt);
    }

    /**
     * A value as a plugin might hand it, whatever its types claim.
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
        $this->expectException(PluginNonsense::class);

        $make();
    }

    public function test_a_checkout_host_s_wildcard_stands_only_before_two_labels(): void
    {
        $this->assertTrue(PaymentCheckoutHosts::isHost('*.pay.example'));
        foreach (['*.com', '*.example', '*', 'pay.*.example'] as $wide) {
            $this->assertFalse(PaymentCheckoutHosts::isHost($wide), "{$wide} covers too much.");
        }
        $this->expectException(PluginNonsense::class);
        new PaymentCheckoutHosts(['*.com']);
    }

    public function test_values_of_their_shape_are_held_as_given(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $year = (int) $at->format('Y') + 3;
        $method = new SavedPaymentMethod('pm_1Nabc', PaymentMethodType::Card, 'Network', '4242', 12, $year);
        $report = new PaymentReport(PaymentReportType::MethodUpdated, 'pm_1Nabc', $at, null, null, null, null, null, $method);
        $dispute = new PaymentReport(PaymentReportType::Dispute, 'dp_1', $at, null, 'ch_1', null, null, new Money(1800, 'USD'), null, PaymentDisputeState::Lost);
        $hosts = new PaymentCheckoutHosts(['*.fields.example'], ['frame.fields.example']);
        $payout = new PaymentSettlement('po_1', $at, new Money(1000, 'USD'), new Money(30, 'USD'), new Money(-430, 'USD'), ['ch_1'], new Money(1500, 'USD'), new Money(100, 'USD'));

        $this->assertSame(['pm_1Nabc', '4242', $year], [$method->token, $method->lastFour, $method->expiryYear]);
        $this->assertStringNotContainsString('pm_1Nabc', print_r($method, true), 'A dump hides the token.');
        $this->assertSame($method, $report->method);
        $this->assertSame(PaymentDisputeState::Lost, $dispute->disputeStatus);
        $this->assertSame(-430, $payout->net->amount, 'A payout that carries more refunds than charges comes to less than nothing.');
        $this->assertTrue((new PaymentCheckoutHosts(['a.fields.example'], ['frame.fields.example']))->within($hosts), 'A wildcard covers a host under it.');
        $this->assertFalse((new PaymentCheckoutHosts(['fields.example']))->within($hosts), 'A wildcard does not cover the name it stands under.');
        $this->assertFalse((new PaymentCheckoutHosts([], [], ['frame.fields.example']))->within($hosts), 'A host is allowed only under the directive that names it.');
        $this->assertSame('https://a.fields.example/v1.js', PaymentPresentation::fields(['https://a.fields.example/v1.js'], $hosts)->scripts[0]);
        $integrity = ['https://a.fields.example/v1.js' => 'sha384-'.str_repeat('Ab+/', 16)];
        $this->assertSame($integrity, PaymentPresentation::fields(['https://a.fields.example/v1.js'], $hosts, [], $integrity)->integrity, 'A script\'s integrity value is carried for the page to write.');
        $this->assertSame([], PaymentPresentation::fields(['https://a.fields.example/v1.js'], $hosts)->integrity);
        $this->assertNull(PaymentPresentation::fields(['https://a.fields.example/v1.js'], $hosts)->nonceAttribute, 'A plugin that names no attribute asks for no nonce.');
        $this->assertSame('data-csp-nonce', PaymentPresentation::fields(['https://a.fields.example/v1.js'], $hosts, [], [], 'data-csp-nonce')->nonceAttribute);
        $this->assertSame('data-'.str_repeat('a', PaymentPresentation::NONCE_ATTRIBUTE_MAX_LENGTH - 5), PaymentPresentation::fields([], $hosts, [], [], 'data-'.str_repeat('a', PaymentPresentation::NONCE_ATTRIBUTE_MAX_LENGTH - 5))->nonceAttribute, 'A name of the most characters is taken.');
        $this->assertNull(PaymentPresentation::redirect('https://pay.example/checkout')->nonceAttribute);
        $this->assertSame([2, '2'], [count((new PaymentMethodPage([new ListedPaymentMethod($method, 'cus_1'), new ListedPaymentMethod($method, 'cus_2')], '2'))->methods), '2']);
        $whole = self::makeExternalPayment($at, new Money(2000, 'USD'), new Money(2000, 'USD'), new Money(2000, 'USD'), $at);
        $this->assertEquals([new Money(2000, 'USD'), new Money(2000, 'USD'), $at], [$whole->donation, $whole->givenBackDonation, $whole->changedAt], 'A donation of the whole, given back whole, and changed as it was taken, are held at their bounds.');
        $paid = new PaymentSubscriptionPayment('I-SUB0000001', 'PAYSUB1', new Money(1, 'USD'), $at, 'payer@example.org');
        $this->assertSame(['I-SUB0000001', 'PAYSUB1', 1, 'payer@example.org'], [$paid->subscriptionKey, $paid->paymentReference, $paid->amount->amount, $paid->payerAddress], 'A subscription\'s payment of the least amount is held as given.');
        $this->assertNull((new PaymentSubscriptionPayment('I-SUB0000001', 'PAYSUB2', new Money(100, 'USD'), $at))->payerAddress, 'A payment that gives no address carries none.');
        $this->assertSame([[$paid], 'next-page'], [(new PaymentSubscriptionPaymentPage([$paid], 'next-page'))->payments, 'next-page']);
        $plain = new ExternalPayment('PAYOUTSIDE2', null, new Money(500, 'USD'), null, $at);
        $this->assertSame([null, null, null], [$plain->donation, $plain->givenBackDonation, $plain->changedAt], 'A payment that says nothing of them carries none.');
    }

    public function test_no_dump_log_or_json_of_a_value_shows_a_method_s_token(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $token = 'pm_secretToken42';
        $method = new SavedPaymentMethod($token, PaymentMethodType::Card, 'Network', '4242');
        $values = [
            'method' => $method,
            'request' => new PaymentChargeRequest('charge-reference-1', 'charge-key-000001', $token, new Money(1800, 'USD'), 'Dues'),
            'updated' => new PaymentReport(PaymentReportType::MethodUpdated, $token, $at, null, null, null, null, null, $method),
            'removed' => new PaymentReport(PaymentReportType::MethodRemoved, $token, $at),
            'completion' => new PaymentCheckoutCompletion('checkout-reference-1', 'checkout-key-0001', new Money(1800, 'USD'), false, 'Dues', ['nonce' => 'cnon:single-use-token-abc']),
        ];
        $record = new LogRecord(new \DateTimeImmutable('@1800000000'), 'test', Level::Info, 'A payment value', $values);

        foreach (['line' => (new LineFormatter)->format($record), 'json' => (new JsonFormatter)->format($record), 'encoded' => (string) json_encode($values), 'dumped' => print_r($values, true)] as $how => $written) {
            $this->assertStringNotContainsString($token, $written, "The {$how} form shows no token.");
            $this->assertStringNotContainsString('cnon:single-use-token-abc', $written, "The {$how} form shows no payer's entry.");
            $this->assertStringContainsString('checkout-reference-1', $written, "The {$how} form still names the checkout.");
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

    public function test_the_development_plugins_are_read_on_a_developers_machine_and_by_the_stage_and_never_by_a_suite_or_production(): void
    {
        $this->assertTrue(IntegrationsServiceProvider::readsDevelopmentPlugins(EnvironmentName::Local, false, false));
        $this->assertTrue(IntegrationsServiceProvider::readsDevelopmentPlugins(EnvironmentName::Testing, true, false), 'The stage\'s server serves requests.');
        $this->assertTrue(IntegrationsServiceProvider::readsDevelopmentPlugins(EnvironmentName::Testing, false, true), 'The stage\'s worker carries what it ordered.');
        $this->assertFalse(IntegrationsServiceProvider::readsDevelopmentPlugins(EnvironmentName::Testing, false, false), 'A PHPUnit run is neither.');
        $this->assertFalse(IntegrationsServiceProvider::readsDevelopmentPlugins(EnvironmentName::Production, true, true));
    }
}
