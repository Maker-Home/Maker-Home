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
 * purpose (docs/design.md INT-5, SEC-26, PAY-54, R204, R205, R354): every case passes for the faithful
 * receiver, and each case that holds a rule fails for a receiver that breaks it, by what it asks of its
 * sender, how it names a call, what it says of a signature, how it answers while its sender is down,
 * what its reasons and its sender's ids hold, whether it judges a call's age when asked back and how it
 * makes processing safe to repeat; and for a subclass that hides its asking back. Each fails for the rule
 * it breaks, by the words of that rule's assertion, and not by some other rule it happens to meet. The
 * same holds for a receiver whose sender signs no time, proven at the door with no age rule and naming
 * every call.
 */
final class WebhookReceiverConformanceFailsBrokenReceiversTest extends TestCase
{
    /** Every case of the suite. */
    private const array CASES = [
        'test_a_genuine_call_is_proven_and_names_its_record',
        'test_a_call_its_sender_sends_again_is_named_by_the_same_sender_s_id_and_another_call_by_another',
        'test_a_forged_call_is_refused_with_a_reason',
        'test_a_genuine_call_signed_long_before_it_arrives_is_refused_with_a_reason',
        'test_a_call_of_a_sender_that_signs_no_time_signed_long_before_it_arrives_is_proven_and_named',
        'test_a_genuine_call_asked_back_long_after_its_event_was_made_is_still_proven',
        'test_a_genuine_call_whose_body_was_changed_is_refused_with_a_reason',
        'test_processing_a_call_twice_has_no_further_effect',
        'test_a_receiver_that_asks_back_asks_for_an_unsigned_call_and_proves_the_genuine_one',
        'test_a_call_its_sender_sends_again_by_the_asking_back_path_is_named_alike_and_another_otherwise',
        'test_a_signed_call_still_to_be_asked_back_says_its_signature_verified',
        'test_a_call_that_names_another_address_is_asked_of_its_fixed_sender_alone',
        'test_a_receiver_that_asks_back_refuses_a_call_its_sender_does_not_confirm',
        'test_what_is_kept_of_a_genuine_call_holds_nothing_it_must_not_and_is_processed_as_the_whole_call',
        'test_a_receiver_says_as_its_manifest_does_whether_it_asks_back_and_gives_the_calls_it_asks_back_for',
        'test_a_call_asked_back_while_its_sender_cannot_be_asked_is_neither_proven_nor_refused_and_is_proven_once_it_can',
        'test_a_call_to_be_asked_back_whose_signature_does_not_verify_never_says_it_did',
        'test_a_proof_says_why_in_plain_words_and_names_a_call_by_nothing_that_reads_as_a_card_s_number',
    ];

    /**
     * Each flaw, with a case of the suite that fails for it and words of the assertion it fails.
     *
     * @return array<string, array{BrokenReceiverFlaw, non-empty-string, non-empty-string}>
     */
    public static function flaws(): array
    {
        $unsigned = 'test_a_receiver_that_asks_back_asks_for_an_unsigned_call_and_proves_the_genuine_one';
        $neverSaysSigned = 'A call whose signature did not verify never says it did';
        $proofs = 'test_a_proof_says_why_in_plain_words_and_names_a_call_by_nothing_that_reads_as_a_card_s_number';
        $manifest = 'test_a_receiver_says_as_its_manifest_does_whether_it_asks_back_and_gives_the_calls_it_asks_back_for';

        return [
            'judged by its body alone' => [BrokenReceiverFlaw::JudgesByBody, $unsigned, 'was asked of its sender, never judged by its body alone'],
            'asked at the address the call names' => [BrokenReceiverFlaw::AsksTheCallsAddress, 'test_a_call_that_names_another_address_is_asked_of_its_fixed_sender_alone', 'asks only an address fixed in the settings'],
            'asked at the door' => [BrokenReceiverFlaw::AsksAtTheDoor, $unsigned, 'The door asks the sender nothing'],
            'asked twice' => [BrokenReceiverFlaw::AsksTwice, $unsigned, 'Asking back asks the sender once.'],
            'named by no sender\'s id' => [BrokenReceiverFlaw::NamesNoCall, 'test_a_call_its_sender_sends_again_by_the_asking_back_path_is_named_alike_and_another_otherwise', 'names the sender\'s id for it'],
            'named by no sender\'s id, sent again' => [BrokenReceiverFlaw::NamesNoCall, 'test_a_call_its_sender_sends_again_is_named_by_the_same_sender_s_id_and_another_call_by_another', 'names the sender\'s id for it'],
            'named by its arrival' => [BrokenReceiverFlaw::NamesByArrival, 'test_a_call_its_sender_sends_again_by_the_asking_back_path_is_named_alike_and_another_otherwise', 'The same call sent again, a day later, is named the same.'],
            'said to be signed, forged' => [BrokenReceiverFlaw::SaysSigned, 'test_a_forged_call_is_refused_with_a_reason', $neverSaysSigned],
            'said to be signed, changed' => [BrokenReceiverFlaw::SaysSigned, 'test_a_genuine_call_whose_body_was_changed_is_refused_with_a_reason', $neverSaysSigned],
            'said to be signed, unconfirmed' => [BrokenReceiverFlaw::SaysSigned, 'test_a_receiver_that_asks_back_refuses_a_call_its_sender_does_not_confirm', $neverSaysSigned],
            'said to be signed, unsigned' => [BrokenReceiverFlaw::SaysSigned, $unsigned, $neverSaysSigned],
            'said to be unsigned, signed' => [BrokenReceiverFlaw::SaysUnsigned, 'test_a_signed_call_still_to_be_asked_back_says_its_signature_verified', 'A call whose signature verified says so.'],
            'processed again under its key' => [BrokenReceiverFlaw::ForgetsTheKey, 'test_processing_a_call_twice_has_no_further_effect', 'Processing a call again under its key has no further effect.'],
            'refused while its sender is down' => [BrokenReceiverFlaw::RefusesWhileTheSenderIsDown, 'test_a_call_asked_back_while_its_sender_cannot_be_asked_is_neither_proven_nor_refused_and_is_proven_once_it_can', 'never proves or refuses the call'],
            'said to be signed for a signature that does not verify' => [BrokenReceiverFlaw::SaysSignedForAnySignature, 'test_a_call_to_be_asked_back_whose_signature_does_not_verify_never_says_it_did', $neverSaysSigned],
            'judged by its age when asked back' => [BrokenReceiverFlaw::AppliesAnAgeRule, 'test_a_genuine_call_asked_back_long_after_its_event_was_made_is_still_proven', 'Asking back has no age rule'],
            'a reason holding a card' => [BrokenReceiverFlaw::ReasonHoldsACard, $proofs, 'is plain words that hold no card\'s number'],
            'a sender\'s id holding a card' => [BrokenReceiverFlaw::SenderIdHoldsACard, $proofs, 'holds what could be a card\'s number, and it outlives the call\'s body'],
            'no call given to be asked back' => [BrokenReceiverFlaw::GivesNoCallToAskBack, $manifest, 'gives a call to be asked back, so the cases of asking back are run for it'],
            'no asking back declared' => [BrokenReceiverFlaw::DeclaresNoAskingBack, $manifest, 'has a manifest that says it asks back'],
            'signing no time, named by no sender\'s id' => [BrokenReceiverFlaw::SignsNoTimeAndNamesNoCall, 'test_a_call_of_a_sender_that_signs_no_time_signed_long_before_it_arrives_is_proven_and_named', 'a call is named by its sender\'s id, since nothing else stops'],
            'signing no time, said to name no call' => [BrokenReceiverFlaw::SignsNoTimeAndNamesNoCall, 'test_a_call_its_sender_sends_again_is_named_by_the_same_sender_s_id_and_another_call_by_another', 'A receiver whose sender signs no time names every call it proves.'],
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

    public function test_every_case_passes_for_the_faithful_receiver_whose_sender_signs_no_time(): void
    {
        foreach (self::CASES as $case) {
            BrokenReceiverSuite::with($case, null, true)->{$case}();
        }

        $this->addToAssertionCount(1);
    }

    /**
     * @param  BrokenReceiverFlaw  $flaw  How the receiver is broken.
     * @param  non-empty-string  $case  The case that holds the rule it breaks.
     * @param  non-empty-string  $words  Words of the assertion that holds that rule.
     */
    #[DataProvider('flaws')]
    public function test_a_case_fails_for_a_receiver_that_breaks_its_rule_by_that_rule_s_own_words(BrokenReceiverFlaw $flaw, string $case, string $words): void
    {
        $failed = null;
        try {
            BrokenReceiverSuite::with($case, $flaw)->{$case}();
        } catch (AssertionFailedError $failure) {
            $failed = $failure;
        }

        $this->assertInstanceOf(AssertionFailedError::class, $failed, "The case {$case} passed a receiver that is broken: {$flaw->value}.");
        $this->assertStringContainsString($words, $failed->getMessage(), "The case {$case} failed a receiver that is broken ({$flaw->value}) by another rule than the one it breaks.");
    }

    public function test_every_flaw_is_shown_failing_a_case(): void
    {
        $shown = array_map(static fn (array $row): BrokenReceiverFlaw => $row[0], self::flaws());

        foreach (BrokenReceiverFlaw::cases() as $flaw) {
            $this->assertContains($flaw, $shown, "The flaw {$flaw->value} is shown failing a case.");
        }
    }
}
