<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\Capabilities\Challenge;
use App\Contracts\Capabilities\ChallengeAnswer;
use App\Contracts\Capabilities\ChallengeInterface;
use App\Contracts\Capabilities\ChallengeRequest;
use App\Contracts\Capabilities\ChallengeVerdict;
use App\Enums\Integrations\ChallengeForm;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * The conformance suite of the `challengeInterface` contract (docs/design.md INT-5, SEC-15): a plugin's
 * own test extends it. A challenge it issued passes with the right answer, once; a wrong answer is a
 * verdict that did not pass, never a refusal; and its own test answers without throwing.
 */
abstract class ChallengeInterfaceConformance extends TestCase
{
    use DetailCases;

    /**
     * The plugin under test, for what it says of itself.
     */
    #[\Override]
    protected function reportingPlugin(): object
    {
        return $this->challenges();
    }

    /**
     * A plugin to try.
     */
    abstract protected function challenges(): ChallengeInterface;

    /**
     * The answer that passes a challenge, as a person at the form would give it.
     *
     * @param  Challenge  $challenge  The challenge.
     */
    abstract protected function passingResponse(Challenge $challenge): string;

    public function test_its_own_test_says_what_it_found_or_why_it_could_not_test(): void
    {
        $outcome = $this->challenges()->selfTest();

        $this->assertNotSame('', trim($outcome instanceof Refusal ? $outcome->message : $outcome->detail), 'It says what it found, or why it could not test.');
    }

    public function test_the_right_answer_passes_once(): void
    {
        $plugin = $this->challenges();
        $challenge = $plugin->issue(new ChallengeRequest(ChallengeForm::SignIn, '192.0.2.10'));
        $this->assertInstanceOf(Challenge::class, $challenge);
        $answer = new ChallengeAnswer($challenge->challengeId, $this->passingResponse($challenge), '192.0.2.10', ChallengeForm::SignIn);

        $first = $plugin->verify($answer);
        $again = $plugin->verify($answer);

        $this->assertInstanceOf(ChallengeVerdict::class, $first);
        $this->assertTrue($first->passed);
        $this->assertInstanceOf(ChallengeVerdict::class, $again);
        $this->assertFalse($again->passed, 'An answer passes one showing of a form only.');
    }

    public function test_a_wrong_answer_is_a_verdict_that_did_not_pass(): void
    {
        $plugin = $this->challenges();
        $challenge = $plugin->issue(new ChallengeRequest(ChallengeForm::Checkout, '192.0.2.11'));
        $this->assertInstanceOf(Challenge::class, $challenge);

        $verdict = $plugin->verify(new ChallengeAnswer($challenge->challengeId, 'wrong', '192.0.2.11', ChallengeForm::Checkout));

        $this->assertInstanceOf(ChallengeVerdict::class, $verdict);
        $this->assertFalse($verdict->passed);
    }

    public function test_an_answer_passes_only_for_the_type_of_form_it_was_drawn_on(): void
    {
        $plugin = $this->challenges();
        $challenge = $plugin->issue(new ChallengeRequest(ChallengeForm::SignIn, '192.0.2.12'));
        $this->assertInstanceOf(Challenge::class, $challenge);

        $verdict = $plugin->verify(new ChallengeAnswer($challenge->challengeId, $this->passingResponse($challenge), '192.0.2.12', ChallengeForm::Checkout));

        $this->assertInstanceOf(ChallengeVerdict::class, $verdict);
        $this->assertFalse($verdict->passed, 'An answer drawn on a sign-in form does not pass for a checkout.');
    }
}
