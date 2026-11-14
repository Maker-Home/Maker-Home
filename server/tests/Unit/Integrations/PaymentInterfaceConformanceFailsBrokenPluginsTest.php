<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Tests\Support\Integrations\Conformance\Broken\UnnamingPaymentSuite;

/**
 * The payment plugin's conformance suite fails a plugin that proves a report by asking back and
 * names no sender's id for it, which nothing would then stop from being worked again when it is posted
 * again (docs/design.md PAY-54, R205), and passes the same plugin naming each.
 */
final class PaymentInterfaceConformanceFailsBrokenPluginsTest extends TestCase
{
    /** The case that holds a report proven by asking back to its sender's id. */
    private const string CASE = 'test_a_report_proven_and_processed_twice_is_named_alike_and_answers_the_same_report_at_the_charge_s_time';

    public function test_a_report_asked_back_and_named_passes_and_one_named_by_nothing_fails(): void
    {
        UnnamingPaymentSuite::with(self::CASE, false)->{self::CASE}();
        $failed = null;
        try {
            UnnamingPaymentSuite::with(self::CASE, true)->{self::CASE}();
        } catch (AssertionFailedError $failure) {
            $failed = $failure;
        }

        $this->assertInstanceOf(AssertionFailedError::class, $failed, 'A report proven by asking back with no sender\'s id passed.');
    }
}
