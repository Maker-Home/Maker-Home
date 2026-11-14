<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance\Broken;

use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\PaymentCharge;
use Tests\Support\Integrations\FakePaymentCompany;
use Tests\Support\Integrations\FakePaymentPlugin;
use Tests\Unit\Integrations\FakePaymentPluginTest;

/**
 * The payment plugin's conformance suite run against the fake payment plugin over a company that
 * signs nothing, and that, asked back, proves a call with no sender's id for it, or faithfully, so a test
 * can see a case pass for the one and fail for the other. It is not a test of its own: nothing collects
 * it, and the test that uses it names each case it runs.
 */
final class UnnamingPaymentSuite extends FakePaymentPluginTest
{
    /** Whether asking back names no call. */
    private bool $unnamed = false;

    /**
     * The suite, its company set up, naming no call asked back or naming each.
     *
     * @param  non-empty-string  $case  The case to be run.
     * @param  bool  $unnamed  Whether asking back names no call.
     */
    public static function with(string $case, bool $unnamed): self
    {
        $suite = new self($case);
        $suite->unnamed = $unnamed;
        $suite->setUp();

        return $suite;
    }

    /**
     * A company that signs nothing, broken as asked.
     */
    #[\Override]
    protected function company(): FakePaymentCompany
    {
        $company = new FakePaymentCompany;
        $company->signsCalls = false;
        if ($this->unnamed) {
            $company->answersWrong['askBack'] = 'unnamed';
        }

        return $company;
    }

    /**
     * A call reporting a charge, sent by the company with no signature.
     *
     * @param  PaymentCharge  $charge  The charge.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function chargeCall(PaymentCharge $charge, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        $body = FakePaymentPlugin::chargeCallBody($callId, $charge);
        $this->company->send($callId, $body);

        return new IncomingCall($body, 'application/json', [], $at);
    }

    /**
     * A call is proven by asking the company back.
     */
    #[\Override]
    protected function provesByAskingBack(): bool
    {
        return true;
    }
}
