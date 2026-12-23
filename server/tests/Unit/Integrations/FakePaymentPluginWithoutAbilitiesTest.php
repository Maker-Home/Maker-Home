<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Enums\Integrations\PaymentPresentationType;
use Tests\Support\Integrations\FakePaymentGateway;

/**
 * The fake payment plugin with no ability at all passes its contract's conformance suite (INT-4, INT-5).
 */
final class FakePaymentPluginWithoutAbilitiesTest extends FakePaymentPluginTest
{
    /**
     * A company whose plugin declares nothing and sends the payer away.
     */
    #[\Override]
    protected function createProvider(): FakePaymentGateway
    {
        $provider = new FakePaymentGateway([]);
        $provider->presents = PaymentPresentationType::Redirect;

        return $provider;
    }
}
