<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\PaymentCharge;
use Tests\Support\Integrations\FakePaymentCompany;
use Tests\Support\Integrations\FakePaymentProvider;

/**
 * The fake payment provider over a company that signs nothing passes its contract's conformance suite
 * too (docs/design.md INT-5, SEC-26, PAY-54): a call reporting a charge is answered ask back at the door,
 * and is proven by asking the company back for the call by its id, so the suite's path for a provider
 * that proves by asking back is proven on a fake.
 */
final class FakePaymentProviderAskingBackTest extends FakePaymentProviderTest
{
    /**
     * A company that signs nothing it sends.
     */
    #[\Override]
    protected function company(): FakePaymentCompany
    {
        $company = new FakePaymentCompany;
        $company->signsCalls = false;

        return $company;
    }

    /**
     * A call reporting a charge, sent by the company with no signature, which it keeps as it sent it.
     *
     * @param  PaymentCharge  $charge  The charge.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function chargeCall(PaymentCharge $charge, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        $body = FakePaymentProvider::chargeCallBody($callId, $charge);
        $this->company->send($callId, $body);

        return new IncomingCall($body, 'application/json', [], $at);
    }

    /**
     * Its company signs nothing, so a call is proven by asking the company back.
     */
    #[\Override]
    protected function provesByAskingBack(): bool
    {
        return true;
    }
}
