<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use Tests\Support\Integrations\FakePaymentGateway;

/**
 * The payment suite run over a fake plugin that keeps each call whole, card and all, as no plugin may
 * ({@see FakePaymentGateway::$keepsWhole}). It is not a test of its own: its name does not end in Test, so
 * the run does not collect it, and {@see KeptCallSuiteTest} runs its case of what is kept to show the
 * suite fails such a plugin.
 */
final class WholeCallKeepingSuite extends FakePaymentPluginTest
{
    /**
     * A company whose plugin keeps its calls whole.
     */
    #[\Override]
    protected function createProvider(): FakePaymentGateway
    {
        $provider = new FakePaymentGateway;
        $provider->keepsWhole = true;

        return $provider;
    }

    /**
     * Run the suite's case of what is kept of a call, as the run would.
     */
    public function runTheCaseOfWhatIsKept(): void
    {
        $this->setUp();
        $this->test_what_is_kept_of_a_call_reporting_a_charge_holds_nothing_of_its_card_but_the_hints_and_reports_the_charge();
    }
}
