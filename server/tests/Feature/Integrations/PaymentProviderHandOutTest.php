<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentProvider;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationKind;
use App\Enums\Integrations\PaymentProviderAbility;
use App\Enums\Integrations\PaymentReportKind;
use App\Enums\Integrations\ProviderState;
use App\Enums\Integrations\ProviderWork;
use App\Enums\Integrations\SubscriptionReportKind;
use App\Services\Integrations\GuardedPaymentProvider;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Integrations\InstalledProvider;
use App\Support\Integrations\RefusingPaymentReports;
use App\Support\Integrations\RefusingSubscriptionReports;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\DevelopmentProviders\SamplePayments\SamplePayments;
use Tests\Support\Integrations\FakePaymentCompany;
use Tests\Support\Integrations\FakePaymentProvider;
use Tests\Support\Integrations\FakeWebhookReceiver;
use Tests\Support\Integrations\RecordingPaymentReports;

/**
 * A payment provider as the registry hands it out (docs/design.md INT-11, INT-15, section 8.2): only
 * inside its guarded wrapper, which keeps the late answer of a call that acted and drops the late answer
 * of one that did not; asks a provider that is history only only to refund and to read, and one that is
 * closing to save nothing new; refuses before the provider is asked what its manifest does not declare,
 * a redirect with no way back and an entry that holds a card number; and holds every answer to what was
 * asked. The application boots with both report seams at their refusing defaults, and a report a
 * provider's call brings in through the door twice is taken once.
 */
final class PaymentProviderHandOutTest extends IntegrationsTestCase
{
    /** The secret the fake's calls are signed with. */
    private const string SECRET = 'payment-call-secret';

    private FakePaymentCompany $company;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->company = new FakePaymentCompany;
        $this->app->instance(FakePaymentCompany::class, $this->company);
    }

    public function test_the_application_boots_with_both_report_seams_at_their_refusing_defaults(): void
    {
        $payments = $this->app->make(PaymentReports::class);
        $subscriptions = $this->app->make(SubscriptionReports::class);
        $at = new \DateTimeImmutable('@1800000000');

        $this->assertInstanceOf(RefusingPaymentReports::class, $payments);
        $this->assertInstanceOf(RefusingSubscriptionReports::class, $subscriptions);
        $refusedPayment = $payments->record(new PaymentReport(PaymentReportKind::Dispute, 'dispute-1', $at, null, 'charge-1'));
        $refusedSubscription = $subscriptions->record(new SubscriptionReport(SubscriptionReportKind::Ended, 'subscription-1', $at));
        $this->assertInstanceOf(Refusal::class, $refusedPayment);
        $this->assertInstanceOf(Refusal::class, $refusedSubscription);
        $this->assertSame([RefusalCode::Unavailable, RefusalCode::Unavailable], [$refusedPayment->code, $refusedSubscription->code]);
        $this->assertInstanceOf(GuardedPaymentProvider::class, $this->handed($this->enable($this->placePayments())), 'A provider that names the payment reports is made with the default.');
    }

    public function test_a_payment_provider_is_handed_only_inside_its_guard_and_charges_once(): void
    {
        $provider = $this->enable($this->placePayments());
        $payments = $this->handed($provider);

        $outcome = $payments->completeCheckout($this->completion('handed', 2500, true));
        $repeat = $payments->completeCheckout($this->completion('handed', 2500, true));

        $this->assertContains($provider->name(), array_map(static fn (InstalledProvider $one): string => $one->name(), $this->app->make(ProviderRegistry::class)->ofCapability(Capability::PaymentProvider)));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $outcome);
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $repeat);
        $this->assertSame(PaymentOutcome::Succeeded, $outcome->charge?->outcome);
        $this->assertSame(['handed' => 1], $this->company->taken);
    }

    public function test_a_charge_answered_after_the_guards_limit_is_recorded_as_answered_with_its_fault(): void
    {
        $provider = $this->enable($this->placePayments());
        $payments = $this->handed($provider);
        $token = $this->savedToken($payments);
        $this->script->misbehave($provider->name(), 'chargeSavedMethod', 'slow');

        $charge = $payments->chargeSavedMethod(new PaymentChargeRequest('late-charge', 'key-late-charge', $token, new Money(1800, 'USD'), 'Dues'));

        $this->assertInstanceOf(PaymentCharge::class, $charge, 'The company took the money, so the answer is kept and the charge is never made again.');
        $this->assertSame([PaymentOutcome::Succeeded, 'fake-ch-late-charge'], [$charge->outcome, $charge->providerReference]);
        $this->assertSame(['timedOut'], DB::table('provider_faults')->where('provider_id', $provider->recordId)->pluck('kind')->all());
    }

    public function test_a_checkout_begun_after_the_guards_limit_is_not_used_and_its_time_is_a_fault(): void
    {
        $provider = $this->enable($this->placePayments());
        $this->script->misbehave($provider->name(), 'beginCheckout', 'slow');

        $start = $this->handed($provider)->beginCheckout($this->checkout('late-begin', 900));

        $this->assertInstanceOf(Refusal::class, $start, 'Beginning moves nothing, so a late beginning is begun again.');
        $this->assertSame(RefusalCode::Unavailable, $start->code);
        $this->assertSame(['timedOut'], DB::table('provider_faults')->where('provider_id', $provider->recordId)->pluck('kind')->all());
    }

    public function test_a_history_only_provider_refunds_and_reads_and_is_refused_every_other_call_that_acts(): void
    {
        $name = $this->placePayments();
        $payments = $this->handed($this->enable($name));
        $token = $this->savedToken($payments);
        $outcome = $payments->completeCheckout($this->completion('before-history', 3000));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $outcome);
        $charge = $outcome->charge;
        $this->assertNotNull($charge?->providerReference);
        $past = $this->handed($this->enable($name, ProviderState::HistoryOnly), ProviderWork::Past);

        $refund = $past->refund(new PaymentRefundRequest('refund-history', 'key-refund-history', 'before-history', $charge->providerReference, new Money(3000, 'USD'), new Money(3000, 'USD')));
        $read = $past->readCharge('before-history');
        $charged = $past->chargeSavedMethod(new PaymentChargeRequest('after-history', 'key-after-history', $token, new Money(100, 'USD'), 'Dues'));
        $begun = $past->beginCheckout($this->checkout('begun-history', 100));
        $removed = $past->removeMethod($token);

        $this->assertInstanceOf(Refusal::class, $this->app->make(ProviderRegistry::class)->paymentProvider($this->provider($name), ProviderWork::Ongoing));
        $this->assertInstanceOf(PaymentRefund::class, $refund);
        $this->assertSame(PaymentOutcome::Succeeded, $refund->outcome);
        $this->assertInstanceOf(PaymentCharge::class, $read);
        foreach ([$charged, $begun, $removed] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertStringContainsString('history only', $refused->message);
        }
        $this->assertArrayNotHasKey('after-history', $this->company->taken);
        $this->assertArrayNotHasKey('begun-history', $this->company->checkouts);
        $this->assertArrayHasKey($token, $this->company->methods);
    }

    public function test_a_closing_provider_saves_no_new_method_and_goes_on_charging_what_it_has(): void
    {
        $name = $this->placePayments();
        $token = $this->savedToken($this->handed($this->enable($name)));
        $this->enable($name, ProviderState::Closing);
        $ongoing = $this->handed($this->provider($name), ProviderWork::Ongoing);

        $new = $this->app->make(ProviderRegistry::class)->paymentProvider($this->provider($name));
        $saving = $ongoing->completeCheckout($this->completion('closing-save', 1000, true));
        $charged = $ongoing->chargeSavedMethod(new PaymentChargeRequest('closing-charge', 'key-closing-charge', $token, new Money(1000, 'USD'), 'Dues'));

        $this->assertInstanceOf(Refusal::class, $new);
        $this->assertInstanceOf(Refusal::class, $saving);
        $this->assertStringContainsString('saves no new method', $saving->message);
        $this->assertInstanceOf(PaymentCharge::class, $charged);
        $this->assertArrayNotHasKey('closing-save', $this->company->taken);
    }

    public function test_an_answer_that_is_not_what_was_asked_is_nonsense_recorded_as_a_fault(): void
    {
        $provider = $this->enable($this->placePayments());
        $payments = $this->handed($provider);
        $token = $this->savedToken($payments);
        foreach (['beginCheckout', 'chargeSavedMethod', 'readCharge'] as $action) {
            $this->script->misbehave($provider->name(), $action, 'nonsense');
        }

        $begun = $payments->beginCheckout($this->checkout('beyond-hosts', 900));
        $charged = $payments->chargeSavedMethod(new PaymentChargeRequest('asked-for', 'key-asked-for', $token, new Money(900, 'USD'), 'Dues'));
        $read = $payments->readCharge('asked-for');

        foreach ([$begun, $charged, $read] as $answer) {
            $this->assertInstanceOf(Refusal::class, $answer);
            $this->assertSame(RefusalCode::Unavailable, $answer->code);
        }
        $this->assertSame(['nonsense', 'nonsense', 'nonsense'], DB::table('provider_faults')->where('provider_id', $provider->recordId)->orderBy('id')->pluck('kind')->all(), 'Hosts its manifest does not name, and another charge, are not answers.');
    }

    public function test_what_its_manifest_does_not_declare_is_refused_before_the_provider_is_asked(): void
    {
        $payments = $this->handed($this->enable($this->placePayments(['abilities' => []])));
        $outcome = $payments->completeCheckout($this->completion('undeclared', 3000, true));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $outcome);
        $this->assertNotNull($outcome->savedMethod);
        $this->assertNotNull($outcome->charge?->providerReference);

        $charged = $payments->chargeSavedMethod(new PaymentChargeRequest('undeclared-charge', 'key-undeclared-charge', $outcome->savedMethod->token, new Money(100, 'USD'), 'Dues'));
        $part = $payments->refund(new PaymentRefundRequest('undeclared-part', 'key-undeclared-part', 'undeclared', $outcome->charge->providerReference, new Money(100, 'USD'), new Money(3000, 'USD')));

        foreach ([$charged, $part] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::Malformed, $refused->code);
        }
        $this->assertSame(['undeclared' => 1], $this->company->taken);
        $this->assertSame([], $this->company->refunds);
        $this->expectException(\LogicException::class);
        $payments->listSavedMethods(new PaymentPageRequest);
    }

    public function test_a_redirect_with_no_way_back_and_an_entry_that_holds_a_card_number_are_refused_before_the_provider_is_asked(): void
    {
        $this->company->presents = PaymentPresentationKind::Redirect;
        $redirect = $this->handed($this->enable($this->placePayments(['presents' => 'redirect', 'checkoutScript' => null, 'scriptHosts' => null, 'frameHosts' => null, 'connectHosts' => null])));
        $fields = $this->handed($this->enable($this->placePayments()));

        $noWayBack = $redirect->beginCheckout(new PaymentCheckoutRequest('no-way-back', 'key-no-way-back', new Money(900, 'USD'), false, 'Dues'));
        $sentAway = $redirect->beginCheckout($this->checkout('sent-away', 900));
        $card = $fields->completeCheckout(new PaymentCheckoutCompletion('card-entry', 'key-card-entry', new Money(900, 'USD'), false, 'Dues', ['testOutcome' => 'succeeded', 'number' => '4111-1111-1111-1111']));

        $this->assertInstanceOf(Refusal::class, $noWayBack);
        $this->assertSame(RefusalCode::Malformed, $noWayBack->code);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $sentAway);
        $this->assertSame('https', parse_url((string) $sentAway->presentation->address, PHP_URL_SCHEME));
        $this->assertInstanceOf(Refusal::class, $card);
        $this->assertSame(RefusalCode::Malformed, $card->code);
        $this->assertSame(['sent-away'], array_keys($this->company->checkouts));
        $this->assertSame([], $this->company->taken);
    }

    public function test_a_provider_that_declares_an_ability_whose_calls_it_lacks_is_handed_to_nothing(): void
    {
        $name = $this->placePayments(['class' => SamplePayments::class, 'abilities' => ['chargesSavedMethod', 'adoptsSavedMethods'], 'services' => [ClockInterface::class], 'webhook' => null, 'scriptHosts' => [], 'frameHosts' => [], 'connectHosts' => []]);

        $handed = $this->app->make(ProviderRegistry::class)->paymentProvider($this->enable($name));

        $this->assertInstanceOf(Refusal::class, $handed);
        $this->assertSame(RefusalCode::InterfaceVersionMismatch, $handed->code);
    }

    public function test_a_report_brought_in_twice_through_the_door_is_taken_once(): void
    {
        $reports = new RecordingPaymentReports;
        $this->app->instance(PaymentReports::class, $reports);
        $provider = $this->enable($this->placePayments());
        $charge = new PaymentCharge('reported-charge', 'fake-ch-reported', PaymentOutcome::Succeeded, null, new Money(1800, 'USD'), new \DateTimeImmutable('@1800000000'));
        $body = FakePaymentProvider::chargeCallBody('event-reported', $charge);
        $headers = FakeWebhookReceiver::signatureHeaders(self::SECRET, $body, $this->app->make(ClockInterface::class)->now()->getTimestamp());

        $this->sendCall($provider->id, $body, $headers)->assertStatus(204);
        $this->sendCall($provider->id, $body, $headers)->assertStatus(204);
        $this->workCalls($provider->id);

        $this->assertCount(1, $reports->reports, 'The second arrival carries the same id of its sender, and is neither stored nor worked again.');
        $this->assertSame(['reported-charge', 'fake-ch-reported', PaymentOutcome::Succeeded], [$reports->reports[0]->reference, $reports->reports[0]->providerReference, $reports->reports[0]->outcome]);
    }

    /**
     * Place a folder of the fake payment provider, with what the test changes.
     *
     * @param  array<string, mixed>  $changes  What differs from the fake's manifest; a null leaves a field out.
     * @return string The provider's name.
     */
    private function placePayments(array $changes = []): string
    {
        return $this->placeProvider([
            'capability' => Capability::PaymentProvider->value,
            'contractVersion' => PaymentProvider::VERSION,
            'class' => FakePaymentProvider::class,
            'abilities' => array_map(static fn (PaymentProviderAbility $ability): string => $ability->value, PaymentProviderAbility::cases()),
            'services' => [ClockInterface::class, PaymentReports::class],
            'presents' => 'fields',
            'checkoutScript' => 'checkout.js',
            'scriptHosts' => [FakePaymentCompany::FIELDS_HOST],
            'frameHosts' => [FakePaymentCompany::FIELDS_HOST],
            'connectHosts' => [FakePaymentCompany::API_HOST],
            ...$changes,
        ]);
    }

    /**
     * Give a provider a state, with the secret its calls are signed with.
     *
     * @param  string  $name  The provider's name.
     * @param  ProviderState  $state  Its state.
     * @param  array<string, string|int|float|bool|null>  $settings  Its settings.
     */
    #[\Override]
    protected function enable(string $name, ProviderState $state = ProviderState::InUse, array $settings = []): InstalledProvider
    {
        return parent::enable($name, $state, $settings === [] && $this->provider($name)->recordId === null ? [FakePaymentProvider::SECRET_SETTING => self::SECRET] : $settings);
    }

    /**
     * The provider as the registry hands it, failing the test where it is refused.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  ProviderWork  $work  What it is wanted for.
     */
    private function handed(InstalledProvider $provider, ProviderWork $work = ProviderWork::New): GuardedPaymentProvider
    {
        $handed = $this->app->make(ProviderRegistry::class)->paymentProvider($provider, $work);
        $this->assertInstanceOf(GuardedPaymentProvider::class, $handed);

        return $handed;
    }

    /**
     * Save a method through a checkout that charges nothing, and answer its token.
     *
     * @param  GuardedPaymentProvider  $payments  The provider.
     */
    private function savedToken(GuardedPaymentProvider $payments): string
    {
        $saved = $payments->completeCheckout($this->completion('save-'.bin2hex(random_bytes(4)), 0, true));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $saved);
        $this->assertNotNull($saved->savedMethod);

        return $saved->savedMethod->token;
    }

    /**
     * A checkout to begin, with its way back.
     *
     * @param  string  $reference  Its reference.
     * @param  int  $amount  What it charges.
     */
    private function checkout(string $reference, int $amount): PaymentCheckoutRequest
    {
        return new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money($amount, 'USD'), false, 'Dues', 'https://frontend.example.org/checkout/return', 'https://frontend.example.org/checkout/cancel', 'state-'.bin2hex(random_bytes(12)));
    }

    /**
     * A completion whose entry succeeds.
     *
     * @param  string  $reference  Its reference.
     * @param  int  $amount  What it charges.
     * @param  bool  $saveMethod  Whether it saves the method.
     */
    private function completion(string $reference, int $amount, bool $saveMethod = false): PaymentCheckoutCompletion
    {
        return new PaymentCheckoutCompletion($reference, 'key-'.$reference, new Money($amount, 'USD'), $saveMethod, 'Dues', ['testOutcome' => 'succeeded']);
    }
}
