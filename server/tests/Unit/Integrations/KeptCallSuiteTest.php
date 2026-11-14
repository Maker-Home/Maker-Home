<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;

/**
 * The payment suite's case of what is kept of a call fails a plugin that keeps a card's details
 * (docs/design.md PAY-1, PAY-3): run over a fake that keeps each call whole, the case fails on the first
 * detail of the card it finds kept.
 */
final class KeptCallSuiteTest extends TestCase
{
    public function test_the_suite_fails_a_plugin_that_keeps_a_card_s_details(): void
    {
        $suite = new WholeCallKeepingSuite('runTheCaseOfWhatIsKept');

        try {
            $suite->runTheCaseOfWhatIsKept();
        } catch (ExpectationFailedException $failed) {
            $this->assertStringContainsString('What is kept of a call holds a detail of a card that is never kept.', $failed->getMessage());

            return;
        }
        $this->fail('The suite passed a plugin that keeps the whole call, card and all.');
    }
}
