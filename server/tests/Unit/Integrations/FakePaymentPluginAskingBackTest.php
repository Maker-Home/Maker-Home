<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\IncomingWebhook;
use Tests\Support\Integrations\FakePaymentGateway;

/**
 * The fake payment plugin over a company that signs nothing passes its contract's conformance suite
 * too (docs/design.md INT-5, SEC-26, PAY-54): a call reporting a charge is answered ask back at the door,
 * and is proven by asking the company back for the call by its id, so the suite's path for a plugin
 * that proves by asking back is proven on a fake.
 */
final class FakePaymentPluginAskingBackTest extends FakePaymentPluginTest
{
    /**
     * A company that signs nothing it sends.
     */
    #[\Override]
    protected function createProvider(): FakePaymentGateway
    {
        $provider = new FakePaymentGateway;
        $provider->signsCalls = false;

        return $provider;
    }

    /**
     * A call of the company's, sent with no signature, which it keeps as it sent it.
     *
     * @param  string  $callId  The call's own id.
     * @param  string  $body  Its body.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function callOf(string $callId, string $body, \DateTimeImmutable $at): IncomingWebhook
    {
        $this->provider->send($callId, $body);

        return new IncomingWebhook($body, 'application/json', [], $at);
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
