<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Integrations\Conformance\Broken\BrokenSearchFlaw;
use Tests\Support\Integrations\Conformance\Broken\BrokenSearchSuite;

/**
 * The search interface's conformance suite tells a plugin that keeps its rules from one broken on purpose
 * (docs/design.md INT-5, ADM-13): every case passes for the faithful plugin, and each case that holds a
 * rule fails for a plugin that breaks it, by the words of that rule's assertion and not by some other
 * rule it happens to meet.
 */
final class SearchInterfaceConformanceFailsBrokenPluginsTest extends TestCase
{
    /** Every case of the suite. */
    private const array CASES = [
        'test_its_own_test_says_what_it_found_or_why_it_could_not_test',
        'test_fitting_a_collection_twice_changes_nothing_the_second_time',
        'test_fitting_a_collection_to_changed_fields_makes_it_again_empty',
        'test_a_document_written_twice_is_one_document_the_later',
        'test_a_document_not_of_its_fields_types_is_refused_and_named_and_the_others_are_written',
        'test_removing_documents_leaves_them_not_held_and_an_id_not_held_is_no_failure',
        'test_what_is_held_is_listed_whole_in_the_byte_order_of_its_ids_a_page_at_a_time_with_its_digest',
        'test_a_word_typed_finds_a_document_that_holds_it_or_a_word_it_begins_and_no_other',
        'test_no_words_loosen_a_condition_whatever_marks_they_hold',
        'test_every_kind_of_condition_holds_as_it_says',
        'test_an_ask_answers_ids_of_its_own_collection_alone',
        'test_an_ask_that_fails_fails_alone',
        'test_an_ask_answers_its_limit_from_its_place_and_says_whether_there_are_more',
        'test_a_plugin_that_says_it_reports_matches_names_the_words_that_matched',
        'test_what_it_says_of_itself_is_a_few_short_lines_and_the_same_each_time',
    ];

    /**
     * Each flaw, with a case of the suite that fails for it and words of the assertion it fails.
     *
     * @return array<string, array{BrokenSearchFlaw, non-empty-string, non-empty-string}>
     */
    public static function flaws(): array
    {
        return [
            'made again though it held its fields' => [BrokenSearchFlaw::RefitsAlways, 'test_fitting_a_collection_twice_changes_nothing_the_second_time', 'Fitting a collection that holds its fields already changes nothing.'],
            'kept the old fields' => [BrokenSearchFlaw::KeepsOldFields, 'test_fitting_a_collection_to_changed_fields_makes_it_again_empty', 'A collection that holds other fields is made again.'],
            'kept the first write' => [BrokenSearchFlaw::KeepsTheFirstWrite, 'test_a_document_written_twice_is_one_document_the_later', 'A document written twice is held once, with the later digest.'],
            'named no refusal' => [BrokenSearchFlaw::NamesNoRefusal, 'test_a_document_not_of_its_fields_types_is_refused_and_named_and_the_others_are_written', 'A document refused is named, and no other.'],
            'refused removing an unknown id' => [BrokenSearchFlaw::RefusesRemovingUnknown, 'test_removing_documents_leaves_them_not_held_and_an_id_not_held_is_no_failure', 'An id not held is no failure.'],
            'listed all but the last' => [BrokenSearchFlaw::ListsAllButTheLast, 'test_what_is_held_is_listed_whole_in_the_byte_order_of_its_ids_a_page_at_a_time_with_its_digest', 'Everything written is listed, in the byte order of its ids.'],
            'loosened a condition by the words' => [BrokenSearchFlaw::WordsLoosenConditions, 'test_no_words_loosen_a_condition_whatever_marks_they_hold', 'No words loosen a condition'],
            'read above as at least' => [BrokenSearchFlaw::AboveIsAtLeast, 'test_every_kind_of_condition_holds_as_it_says', 'Above is greater than, not equal.'],
            'answered from every collection' => [BrokenSearchFlaw::AnswersEveryCollection, 'test_an_ask_answers_ids_of_its_own_collection_alone', 'An ask answers ids of its own collection alone.'],
            'failed every ask for one' => [BrokenSearchFlaw::OneFailureFailsAll, 'test_an_ask_that_fails_fails_alone', 'One ask that fails does not fail them all.'],
            'never said there were more' => [BrokenSearchFlaw::NeverMore, 'test_an_ask_answers_its_limit_from_its_place_and_says_whether_there_are_more', 'There are more beyond the first two.'],
        ];
    }

    public function test_every_case_passes_for_the_faithful_plugin(): void
    {
        foreach (self::CASES as $case) {
            BrokenSearchSuite::with($case, null)->{$case}();
        }

        $cases = array_values(array_filter(get_class_methods(BrokenSearchSuite::class), static fn (string $method): bool => str_starts_with($method, 'test_')));
        $listed = self::CASES;
        sort($cases);
        sort($listed);
        $this->assertSame($listed, $cases, 'Every case of the suite is run here.');
    }

    /**
     * @param  BrokenSearchFlaw  $flaw  How the plugin is broken.
     * @param  non-empty-string  $case  The case that holds the rule it breaks.
     * @param  non-empty-string  $words  Words of the assertion that holds that rule.
     */
    #[DataProvider('flaws')]
    public function test_a_case_fails_for_a_plugin_that_breaks_its_rule_by_that_rule_s_own_words(BrokenSearchFlaw $flaw, string $case, string $words): void
    {
        $failed = null;
        try {
            BrokenSearchSuite::with($case, $flaw)->{$case}();
        } catch (AssertionFailedError $failure) {
            $failed = $failure;
        }

        $this->assertInstanceOf(AssertionFailedError::class, $failed, "The case {$case} passed a plugin that is broken: {$flaw->value}.");
        $this->assertStringContainsString($words, $failed->getMessage(), "The case {$case} failed a plugin that is broken ({$flaw->value}) by another rule than the one it breaks.");
    }

    public function test_every_flaw_is_shown_failing_a_case(): void
    {
        $shown = array_map(static fn (array $row): BrokenSearchFlaw => $row[0], self::flaws());

        foreach (BrokenSearchFlaw::cases() as $flaw) {
            $this->assertContains($flaw, $shown, "The flaw {$flaw->value} is shown failing a case.");
        }
    }
}
