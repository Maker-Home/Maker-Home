<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance\Broken;

use Tests\Support\Integrations\FakePaymentGateway;
use Tests\Unit\Integrations\FakePaymentPluginTest;

/**
 * The payment interface's conformance suite run against the fake payment plugin broken in one way, or
 * not at all, so a test can see a case pass for the faithful plugin and fail for a broken one. It is not
 * a test of its own: nothing collects it, and the test that uses it names each case it runs.
 */
final class BrokenPaymentSuite extends FakePaymentPluginTest
{
    /** How the plugin is broken; null for not at all. */
    private ?BrokenPaymentFlaw $flaw = null;

    /**
     * The suite, its company set up, with the plugin broken in one way or not at all.
     *
     * @param  non-empty-string  $case  The case to be run.
     * @param  ?BrokenPaymentFlaw  $flaw  The flaw.
     */
    public static function with(string $case, ?BrokenPaymentFlaw $flaw): self
    {
        $suite = new self($case);
        $suite->flaw = $flaw;
        $suite->setUp();

        return $suite;
    }

    /**
     * A company whose plugin is broken as asked.
     */
    #[\Override]
    protected function createProvider(): FakePaymentGateway
    {
        $provider = new FakePaymentGateway;
        match ($this->flaw) {
            BrokenPaymentFlaw::SavesAgainAfterRemoval => $provider->answersWrong['completeCheckout'] = 'savesAgain',
            BrokenPaymentFlaw::RefundsByCompanyIdAlone => $provider->answersWrong['refund'] = 'byCompanyIdAlone',
            BrokenPaymentFlaw::RefundsByReferenceAlone => $provider->answersWrong['refund'] = 'byReferenceAlone',
            BrokenPaymentFlaw::KeepsASavedCardsHolder => $provider->answersWrong['keep'] = 'methodCardholder',
            null => null,
        };

        return $provider;
    }
}
