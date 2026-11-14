<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentCheckoutHosts;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentPresentation;
use App\Contracts\Capabilities\PaymentProvider;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\Capabilities\PaymentSavedMethod;
use App\Contracts\Capabilities\PaymentSettlement;
use App\Contracts\Capabilities\ProviderNonsense;
use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Enums\EnvironmentName;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentMethodKind;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentProviderAbility;
use App\Enums\Integrations\PaymentReportKind;
use App\Enums\Integrations\SubscriptionReportKind;
use App\Providers\IntegrationsServiceProvider;
use App\Services\Integrations\ProviderFolders;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Memberships\Money;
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
    public function test_the_capability_has_its_contract_its_version_and_its_abilities_and_the_seams_may_be_handed(): void
    {
        $this->assertSame(PaymentProvider::class, Capability::PaymentProvider->contract());
        $this->assertSame(PaymentProvider::VERSION, Capability::PaymentProvider->contractVersion());
        $this->assertSame(PaymentProviderAbility::cases(), Capability::PaymentProvider->abilities());
        $this->assertContains(PaymentReports::class, ProviderFolders::SERVICES);
        $this->assertContains(SubscriptionReports::class, ProviderFolders::SERVICES);
        $this->assertNotContains(PaymentReports::class, ProviderFolders::OUTSIDE_SERVICES, 'Handing over a report reaches nothing outside.');
        foreach (PaymentProviderAbility::cases() as $ability) {
            $interface = $ability->interface();
            $this->assertTrue($interface === null || interface_exists($interface), "{$ability->value} names an interface there is.");
        }
    }

    public function test_a_card_number_is_found_however_it_is_written_and_a_longer_id_is_not(): void
    {
        $this->assertTrue(PaymentCardDigits::holdsCardNumber('4242424242424242'));
        $this->assertTrue(PaymentCardDigits::holdsCardNumber('card 4111-1111-1111-1111 here'));
        $this->assertTrue(PaymentCardDigits::holdsCardNumber('tok_4111 1111 1111 1111'));
        $this->assertTrue(PaymentCardDigits::anyHoldsCardNumber(['outer' => ['inner' => '5555 5555 5555 4444']]));
        $this->assertFalse(PaymentCardDigits::holdsCardNumber('4242424242424241'), 'A run that fails the Luhn check is no card number.');
        $this->assertFalse(PaymentCardDigits::holdsCardNumber('42424242424242424242'), 'A run longer than any card number is an id.');
        $this->assertFalse(PaymentCardDigits::holdsCardNumber('pm4242424242424242x'), 'A run inside letters is part of an id.');
        $this->assertFalse(PaymentCardDigits::anyHoldsCardNumber(['testOutcome' => 'succeeded', 'last' => '4242']));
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

        return [
            'a token that is a card number' => [static fn (): object => new PaymentSavedMethod('4242424242424242', PaymentMethodKind::Card)],
            'a hint of more than four digits' => [static fn (): object => new PaymentSavedMethod('tok-1', PaymentMethodKind::Card, 'Network', '42424')],
            'an expiry month with no year' => [static fn (): object => new PaymentSavedMethod('tok-1', PaymentMethodKind::Card, null, null, 12)],
            'a failed charge with no reason' => [static fn (): object => new PaymentCharge('ref-1', null, PaymentOutcome::Failed, null, $money, $at)],
            'a reason for a charge that succeeded' => [static fn (): object => new PaymentCharge('ref-1', 'ch-1', PaymentOutcome::Succeeded, PaymentFailureReason::NeverWorks, $money, $at)],
            'a charge that succeeded with no id' => [static fn (): object => new PaymentCharge('ref-1', null, PaymentOutcome::Succeeded, null, $money, $at)],
            'a failed authorization not captured' => [static fn (): object => new PaymentCharge('ref-1', null, PaymentOutcome::Failed, PaymentFailureReason::TryAgainLater, $money, $at, false)],
            'words that carry a card number' => [static fn (): object => new PaymentCharge('ref-1', 'ch-1', PaymentOutcome::Succeeded, null, $money, $at, true, 'paid with 4242424242424242')],
            'a completed checkout that did nothing and says nothing' => [static fn (): object => new PaymentCheckoutOutcome(null)],
            'a redirect to a plain address' => [static fn (): object => PaymentPresentation::redirect('http://pay.example/checkout')],
            'a script from a host it does not name' => [static fn (): object => PaymentPresentation::fields(['https://other.example/fields.js'], new PaymentCheckoutHosts(['fields.example']))],
            'a host with a scheme' => [static fn (): object => new PaymentCheckoutHosts(['https://fields.example'])],
            'settings that carry a card number' => [static fn (): object => PaymentPresentation::fields([], new PaymentCheckoutHosts, ['card' => '4242424242424242'])],
            'a refund report that names no charge' => [static fn (): object => new PaymentReport(PaymentReportKind::Refund, 're-1', $at, null, null, PaymentOutcome::Succeeded)],
            'a charge report that does not say where it stands' => [static fn (): object => new PaymentReport(PaymentReportKind::Charge, 'ch-1', $at)],
            'a method report that carries no method' => [static fn (): object => new PaymentReport(PaymentReportKind::MethodUpdated, 'tok-1', $at)],
            'a subscription payment that names no payment' => [static fn (): object => new SubscriptionReport(SubscriptionReportKind::PaymentReceived, 'sub-1', $at)],
            'a payout that does not add up' => [static fn (): object => new PaymentSettlement('po-1', $at, new Money(1000, 'USD'), new Money(30, 'USD'), new Money(980, 'USD'))],
        ];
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
        $hosts = new PaymentCheckoutHosts(['*.fields.example'], ['frame.fields.example']);

        $this->assertSame(['pm_1Nabc', '4242', $year], [$method->token, $method->lastFour, $method->expiryYear]);
        $this->assertStringNotContainsString('pm_1Nabc', print_r($method, true), 'A dump hides the token.');
        $this->assertSame($method, $report->method);
        $this->assertTrue((new PaymentCheckoutHosts(['a.fields.example'], ['frame.fields.example']))->within($hosts), 'A wildcard covers a host under it.');
        $this->assertFalse((new PaymentCheckoutHosts(['fields.example']))->within($hosts), 'A wildcard does not cover the name it stands under.');
        $this->assertFalse((new PaymentCheckoutHosts([], [], ['frame.fields.example']))->within($hosts), 'A host is allowed only under the directive that names it.');
        $this->assertSame('https://a.fields.example/v1.js', PaymentPresentation::fields(['https://a.fields.example/v1.js'], $hosts)->scripts[0]);
    }

    public function test_a_request_the_core_builds_is_refused_when_it_is_not_of_its_shape(): void
    {
        $money = new Money(500, 'USD');
        $refusals = 0;
        foreach ([
            static fn (): object => new PaymentCheckoutRequest('ref 1', 'key', $money, false, 'Dues'),
            static fn (): object => new PaymentCheckoutRequest('ref-1', 'key', new Money(0, 'USD'), false, 'Dues'),
            static fn (): object => new PaymentCheckoutRequest('ref-1', 'key', $money, false, 'Dues', 'https://frontend.example/checkout/return'),
            static fn (): object => new PaymentCheckoutRequest('ref-1', 'key', $money, false, 'Dues', 'https://frontend.example/checkout/return', 'https://frontend.example/checkout/cancel', 'short'),
            static fn (): object => new PaymentRefundRequest('re-1', 'key', 'ref-1', 'ch-1', new Money(600, 'USD'), $money),
            static fn (): object => new PaymentRefundRequest('re-1', 'key', 'ref-1', 'ch-1', new Money(100, 'EUR'), $money),
        ] as $make) {
            try {
                $make();
            } catch (\InvalidArgumentException) {
                $refusals++;
            }
        }

        $this->assertSame(6, $refusals);
        $this->assertTrue((new PaymentRefundRequest('re-1', 'key', 'ref-1', 'ch-1', new Money(100, 'USD'), $money))->isPartial());
        $this->assertFalse((new PaymentRefundRequest('re-1', 'key', 'ref-1', 'ch-1', $money, $money))->isPartial());
        $this->assertTrue((new PaymentCheckoutRequest('ref-1', 'key', new Money(0, 'USD'), true, 'Save'))->amount->amount === 0, 'A checkout that only saves charges nothing.');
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
