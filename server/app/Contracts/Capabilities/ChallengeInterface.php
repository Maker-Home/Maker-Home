<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Refusal;

/**
 * The `challengeInterface` capability (docs/design.md section 6.2, SEC-15): the proof, in front of a public
 * form, that the caller is a person. The core decides when a form demands one; the plugin issues it and
 * judges the answer, which passes only for the type of form the challenge was drawn on.
 */
interface ChallengeInterface extends PluginInterface
{
    /** The contract's version (INT-12). */
    public const string VERSION = '3';

    /**
     * Issue a challenge for one showing of a form.
     *
     * @param  ChallengeRequest  $request  The form and the caller.
     * @return Challenge|Refusal A refusal with code `unavailable` when the service cannot issue one now.
     */
    public function issue(ChallengeRequest $request): Challenge|Refusal;

    /**
     * Judge the answer a caller sent with the form. A wrong answer is a verdict, not a refusal.
     *
     * @param  ChallengeAnswer  $answer  The answer.
     * @return ChallengeVerdict|Refusal A refusal with code `unavailable` when the service cannot judge now.
     */
    public function verify(ChallengeAnswer $answer): ChallengeVerdict|Refusal;
}
