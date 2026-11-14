<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentProvider;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\ProviderSettings;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationKind;
use App\Enums\Integrations\PaymentProviderAbility;
use Tests\Support\Integrations\Conformance\PaymentProviderConformance;
use Tests\Support\Integrations\FakePaymentCompany;
use Tests\Support\Integrations\FakePaymentProvider;
use Tests\Support\Integrations\FakeWebhookReceiver;
use Tests\Support\Integrations\MemoryProviderStore;
use Tests\Support\Integrations\ProviderScript;
use Tests\Support\Integrations\RecordingPaymentReports;
use Tests\Support\Integrations\StoppedClock;

/**
 * The fake payment provider passes its contract's conformance suite with every ability and its own fields
 * (docs/design.md INT-5, section 8.2), and receives calls as a payment company sends them.
 */
class FakePaymentProviderTest extends PaymentProviderConformance
{
    /** The secret its calls are signed with in the test. */
    protected const string SECRET = 'fake-signing-secret';

    protected FakePaymentCompany $company;

    protected RecordingPaymentReports $reports;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->company();
        $this->reports = new RecordingPaymentReports;
    }

    /**
     * The company the fake works over in this test.
     */
    protected function company(): FakePaymentCompany
    {
        return new FakePaymentCompany;
    }

    /**
     * A fake over the test's company.
     */
    #[\Override]
    protected function provider(): PaymentProvider
    {
        return new FakePaymentProvider(
            new ProviderContext('FakePayments', new ProviderSettings([FakePaymentProvider::SECRET_SETTING => self::SECRET]), new MemoryProviderStore),
            $this->company,
            new ProviderScript,
            $this->reports,
            new StoppedClock(new \DateTimeImmutable('@1800000000')),
        );
    }

    /**
     * What its company lets it do.
     *
     * @return list<PaymentProviderAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        return $this->company->declared;
    }

    /**
     * How its company shows a checkout.
     */
    #[\Override]
    protected function presents(): PaymentPresentationKind
    {
        return $this->company->presents;
    }

    /**
     * The fake's test field, which names the outcome.
     *
     * @param  PaymentCheckoutStart  $start  How the checkout began.
     * @param  PaymentOutcome  $outcome  How it is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function entryFor(PaymentCheckoutStart $start, PaymentOutcome $outcome, ?PaymentFailureReason $reason = null): array
    {
        return ['testOutcome' => FakePaymentCompany::wordFor($outcome, $reason)];
    }

    /**
     * The fake's field for how later charges to a saved method end.
     *
     * @param  PaymentOutcome  $outcome  How a later charge is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function chargesLater(PaymentOutcome $outcome, ?PaymentFailureReason $reason): array
    {
        return ['laterOutcome' => FakePaymentCompany::wordFor($outcome, $reason)];
    }

    /**
     * What its company took under a reference.
     *
     * @param  string  $reference  The reference.
     */
    #[\Override]
    protected function timesTaken(string $reference): int
    {
        return $this->company->taken[$reference] ?? 0;
    }

    /**
     * A call reporting a charge, signed as the company signs one.
     *
     * @param  PaymentCharge  $charge  The charge.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function chargeCall(PaymentCharge $charge, string $callId, \DateTimeImmutable $at): ?IncomingCall
    {
        $body = FakePaymentProvider::chargeCallBody($callId, $charge);

        return new IncomingCall($body, 'application/json', FakeWebhookReceiver::signatureHeaders(self::SECRET, $body, $at->getTimestamp()), $at);
    }

    /**
     * What it handed to the recording reports.
     *
     * @return list<PaymentReport>
     */
    #[\Override]
    protected function reportsHanded(): array
    {
        return $this->reports->reports;
    }
}
