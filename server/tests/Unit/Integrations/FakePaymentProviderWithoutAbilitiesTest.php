<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Enums\Integrations\PaymentPresentationKind;
use Tests\Support\Integrations\FakePaymentCompany;

/**
 * The fake payment provider with no ability at all, sending its payer to its own page, passes its
 * contract's conformance suite too (docs/design.md INT-4, INT-5): it charges only through a checkout,
 * refunds only whole, and refuses every call its abilities leave out.
 */
final class FakePaymentProviderWithoutAbilitiesTest extends FakePaymentProviderTest
{
    /**
     * A company whose provider declares nothing and sends the payer away.
     */
    #[\Override]
    protected function company(): FakePaymentCompany
    {
        $company = new FakePaymentCompany([]);
        $company->presents = PaymentPresentationKind::Redirect;

        return $company;
    }
}
