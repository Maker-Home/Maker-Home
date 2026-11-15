<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Integrations\Conformance\Broken\BrokenTextReplyFlaw;
use Tests\Support\Integrations\Conformance\Broken\BrokenTextReplySuite;

/**
 * The cases a text transport's receiver is held to for replies tell a receiver that keeps their rules from
 * one broken on purpose (docs/design.md MSG-9, LOG-3): every case passes for the faithful receiver, and
 * each case that holds a rule fails for a receiver that breaks it, by what it hands the core, what it
 * keeps of a reply and how it answers the core's refusal.
 */
final class TextReplyCasesFailBrokenReceiversTest extends TestCase
{
    /** Every case of the trait. */
    private const array CASES = [
        'test_a_reply_of_stop_is_handed_to_the_core_as_a_stop_at_the_number_it_came_from',
        'test_a_reply_that_asks_for_help_is_handed_to_the_core_as_help_and_stops_nothing',
        'test_a_reply_that_is_neither_is_handed_nothing_though_it_holds_the_word_stop',
        'test_what_is_kept_of_a_reply_that_is_neither_holds_neither_its_words_nor_its_number',
        'test_a_reply_the_core_cannot_take_now_holds_its_call',
        'test_a_stop_worked_twice_has_no_further_effect_at_the_core',
    ];

    /**
     * Each flaw, with a case that fails for it.
     *
     * @return array<string, array{BrokenTextReplyFlaw, non-empty-string}>
     */
    public static function flaws(): array
    {
        return [
            'a stop handed as nothing' => [BrokenTextReplyFlaw::TellsNoStop, 'test_a_reply_of_stop_is_handed_to_the_core_as_a_stop_at_the_number_it_came_from'],
            'a stop handed as help' => [BrokenTextReplyFlaw::StopIsHelp, 'test_a_reply_of_stop_is_handed_to_the_core_as_a_stop_at_the_number_it_came_from'],
            'any word of stop read as one' => [BrokenTextReplyFlaw::ReadsAnyStop, 'test_a_reply_that_is_neither_is_handed_nothing_though_it_holds_the_word_stop'],
            'the words kept' => [BrokenTextReplyFlaw::KeepsTheWords, 'test_what_is_kept_of_a_reply_that_is_neither_holds_neither_its_words_nor_its_number'],
            'the core\'s refusal ignored' => [BrokenTextReplyFlaw::IgnoresTheRefusal, 'test_a_reply_the_core_cannot_take_now_holds_its_call'],
            'the number changed when worked again' => [BrokenTextReplyFlaw::ChangesTheNumber, 'test_a_stop_worked_twice_has_no_further_effect_at_the_core'],
        ];
    }

    public function test_every_case_passes_for_the_faithful_receiver(): void
    {
        foreach (self::CASES as $case) {
            BrokenTextReplySuite::with($case, null)->{$case}();
        }

        $cases = array_values(array_filter(get_class_methods(BrokenTextReplySuite::class), static fn (string $method): bool => str_starts_with($method, 'test_')));
        $listed = self::CASES;
        sort($cases);
        sort($listed);
        $this->assertSame($listed, $cases, 'Every case of the trait is run here.');
    }

    /**
     * @param  BrokenTextReplyFlaw  $flaw  How the receiver is broken.
     * @param  non-empty-string  $case  The case that holds the rule it breaks.
     */
    #[DataProvider('flaws')]
    public function test_a_case_fails_for_a_receiver_that_breaks_its_rule(BrokenTextReplyFlaw $flaw, string $case): void
    {
        $failed = null;
        try {
            BrokenTextReplySuite::with($case, $flaw)->{$case}();
        } catch (AssertionFailedError $failure) {
            $failed = $failure;
        }

        $this->assertInstanceOf(AssertionFailedError::class, $failed, "The case {$case} passed a receiver that is broken: {$flaw->value}.");
    }
}
