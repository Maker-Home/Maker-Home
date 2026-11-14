<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Integrations\Conformance\Broken\BrokenReceiverFlaw;
use Tests\Support\Integrations\Conformance\Broken\BrokenReceiverSuite;

/**
 * The webhook receiver's conformance suite tells a receiver that keeps its rules from one broken on
 * purpose (docs/design.md SEC-26, PAY-54, R204, R205): every case passes for the faithful receiver, and
 * each case that holds a rule fails for a receiver that breaks it, by what it asks of its sender, how it
 * names a call, what it says of a signature and how it makes processing safe to repeat.
 */
final class WebhookReceiverConformanceFailsBrokenReceiversTest extends TestCase
{
    /** Every case of the suite. */
    private const array CASES = [
        'test_a_genuine_call_is_proven_and_names_its_record',
        'test_a_call_its_sender_sends_again_is_named_by_the_same_sender_s_id_and_another_call_by_another',
        'test_a_forged_call_is_refused_with_a_reason',
        'test_a_genuine_call_signed_long_before_it_arrives_is_refused_with_a_reason',
        'test_a_genuine_call_asked_back_long_after_its_event_was_made_is_still_proven',
        'test_a_genuine_call_whose_body_was_changed_is_refused_with_a_reason',
        'test_processing_a_call_twice_has_no_further_effect',
        'test_a_receiver_that_asks_back_asks_for_an_unsigned_call_and_proves_the_genuine_one',
        'test_a_call_its_sender_sends_again_by_the_asking_back_path_is_named_alike_and_another_otherwise',
        'test_a_signed_call_still_to_be_asked_back_says_its_signature_verified',
        'test_a_call_that_names_another_address_is_asked_of_its_fixed_sender_alone',
        'test_a_receiver_that_asks_back_refuses_a_call_its_sender_does_not_confirm',
        'test_what_is_kept_of_a_genuine_call_holds_nothing_it_must_not_and_is_processed_as_the_whole_call',
    ];

    /**
     * Each flaw, with a case of the suite that fails for it.
     *
     * @return array<string, array{BrokenReceiverFlaw, non-empty-string}>
     */
    public static function flaws(): array
    {
        return [
            'judged by its body alone' => [BrokenReceiverFlaw::JudgesByBody, 'test_a_receiver_that_asks_back_asks_for_an_unsigned_call_and_proves_the_genuine_one'],
            'asked at the address the call names' => [BrokenReceiverFlaw::AsksTheCallsAddress, 'test_a_call_that_names_another_address_is_asked_of_its_fixed_sender_alone'],
            'asked at the door' => [BrokenReceiverFlaw::AsksAtTheDoor, 'test_a_receiver_that_asks_back_asks_for_an_unsigned_call_and_proves_the_genuine_one'],
            'asked twice' => [BrokenReceiverFlaw::AsksTwice, 'test_a_receiver_that_asks_back_asks_for_an_unsigned_call_and_proves_the_genuine_one'],
            'named by no sender\'s id' => [BrokenReceiverFlaw::NamesNoCall, 'test_a_call_its_sender_sends_again_by_the_asking_back_path_is_named_alike_and_another_otherwise'],
            'named by no sender\'s id, sent again' => [BrokenReceiverFlaw::NamesNoCall, 'test_a_call_its_sender_sends_again_is_named_by_the_same_sender_s_id_and_another_call_by_another'],
            'named by its arrival' => [BrokenReceiverFlaw::NamesByArrival, 'test_a_call_its_sender_sends_again_by_the_asking_back_path_is_named_alike_and_another_otherwise'],
            'said to be signed, forged' => [BrokenReceiverFlaw::SaysSigned, 'test_a_forged_call_is_refused_with_a_reason'],
            'said to be signed, changed' => [BrokenReceiverFlaw::SaysSigned, 'test_a_genuine_call_whose_body_was_changed_is_refused_with_a_reason'],
            'said to be signed, unconfirmed' => [BrokenReceiverFlaw::SaysSigned, 'test_a_receiver_that_asks_back_refuses_a_call_its_sender_does_not_confirm'],
            'said to be signed, unsigned' => [BrokenReceiverFlaw::SaysSigned, 'test_a_receiver_that_asks_back_asks_for_an_unsigned_call_and_proves_the_genuine_one'],
            'said to be unsigned, signed' => [BrokenReceiverFlaw::SaysUnsigned, 'test_a_signed_call_still_to_be_asked_back_says_its_signature_verified'],
            'processed again under its key' => [BrokenReceiverFlaw::ForgetsTheKey, 'test_processing_a_call_twice_has_no_further_effect'],
        ];
    }

    public function test_every_case_passes_for_the_faithful_receiver(): void
    {
        foreach (self::CASES as $case) {
            BrokenReceiverSuite::with($case, null)->{$case}();
        }

        $cases = array_values(array_filter(get_class_methods(BrokenReceiverSuite::class), static fn (string $method): bool => str_starts_with($method, 'test_')));
        $listed = self::CASES;
        sort($cases);
        sort($listed);
        $this->assertSame($listed, $cases, 'Every case of the suite is run here.');
    }

    /**
     * @param  BrokenReceiverFlaw  $flaw  How the receiver is broken.
     * @param  non-empty-string  $case  The case that holds the rule it breaks.
     */
    #[DataProvider('flaws')]
    public function test_a_case_fails_for_a_receiver_that_breaks_its_rule(BrokenReceiverFlaw $flaw, string $case): void
    {
        $failed = null;
        try {
            BrokenReceiverSuite::with($case, $flaw)->{$case}();
        } catch (AssertionFailedError $failure) {
            $failed = $failure;
        }

        $this->assertInstanceOf(AssertionFailedError::class, $failed, "The case {$case} passed a receiver that is broken: {$flaw->value}.");
    }
}
