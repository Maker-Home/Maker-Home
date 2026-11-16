<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Integrations\Conformance\Broken\BrokenPaymentFlaw;
use Tests\Support\Integrations\Conformance\Broken\BrokenPaymentSuite;
use Tests\Support\Integrations\Conformance\Broken\UnnamingPaymentSuite;

/**
 * The payment interface's conformance suite fails a plugin that proves a report by asking back and
 * names no sender's id for it, which nothing would then stop from being worked again when it is posted
 * again (docs/design.md PAY-54, R205), and passes the same plugin naming each. It fails a plugin that
 * saves a method anew when a checkout is completed again after its method was removed, one that refunds
 * a charge it did not take, found by one of its two ids alone, and one that keeps a saved card's holder
 * from a call (INT-5, INT-9, PAY-1), each by the words of the rule it breaks, and passes the faithful one.
 */
final class PaymentInterfaceConformanceFailsBrokenPluginsTest extends TestCase
{
    /** The case that holds a report proven by asking back to its sender's id. */
    private const string CASE = 'test_a_report_proven_and_processed_twice_is_named_alike_and_answers_the_same_report_at_the_charge_s_time';

    /**
     * Each flaw, with the case that fails for it and words of the assertion it fails.
     *
     * @return array<string, array{BrokenPaymentFlaw, non-empty-string, non-empty-string}>
     */
    public static function flaws(): array
    {
        $refund = 'test_a_refund_of_a_charge_it_did_not_take_is_not_found_and_gives_nothing_back';

        return [
            'a method saved anew' => [BrokenPaymentFlaw::SavesAgainAfterRemoval, 'test_a_checkout_completed_again_after_its_method_was_removed_saves_it_no_second_time', 'answers no method, or the one it saved, and saves none anew'],
            'a refund found by the company\'s id alone' => [BrokenPaymentFlaw::RefundsByCompanyIdAlone, $refund, 'is refused: it did not take that charge'],
            'a refund found by the reference alone' => [BrokenPaymentFlaw::RefundsByReferenceAlone, $refund, 'is refused: it did not take that charge'],
            'a saved card\'s holder kept' => [BrokenPaymentFlaw::KeepsASavedCardsHolder, 'test_what_is_kept_of_each_other_type_of_call_holds_nothing_of_a_card_but_the_hints_and_is_reported', 'holds a detail of a card that is never kept'],
        ];
    }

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
        $this->assertStringContainsString('names the sender\'s id for it', $failed->getMessage(), 'The case failed it by another rule than the one it breaks.');
    }

    /**
     * @param  BrokenPaymentFlaw  $flaw  How the plugin is broken.
     * @param  non-empty-string  $case  The case that holds the rule it breaks.
     * @param  non-empty-string  $words  Words of the assertion that holds that rule.
     */
    #[DataProvider('flaws')]
    public function test_a_case_passes_the_faithful_plugin_and_fails_one_that_breaks_its_rule_by_that_rule_s_own_words(BrokenPaymentFlaw $flaw, string $case, string $words): void
    {
        BrokenPaymentSuite::with($case, null)->{$case}();
        $failed = null;
        try {
            BrokenPaymentSuite::with($case, $flaw)->{$case}();
        } catch (AssertionFailedError $failure) {
            $failed = $failure;
        }

        $this->assertInstanceOf(AssertionFailedError::class, $failed, "The case {$case} passed a plugin that is broken: {$flaw->value}.");
        $this->assertStringContainsString($words, $failed->getMessage(), "The case {$case} failed a plugin that is broken ({$flaw->value}) by another rule than the one it breaks.");
    }

    public function test_every_flaw_is_shown_failing_a_case(): void
    {
        $shown = array_map(static fn (array $row): BrokenPaymentFlaw => $row[0], self::flaws());

        foreach (BrokenPaymentFlaw::cases() as $flaw) {
            $this->assertContains($flaw, $shown, "The flaw {$flaw->value} is shown failing a case.");
        }
    }
}
