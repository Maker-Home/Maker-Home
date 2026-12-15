<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSecondFactorStep;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\SecondFactor\SecondFactorType;
use App\Http\Requests\FrontendSecondFactorStep\AnswerSecondFactorStepRequest;
use App\Http\Resources\FrontendSignIn\FrontendSignIn;
use App\Services\SecondFactorPages\StepFlows;
use App\Support\Api\RefusalResponse;
use App\Support\Refusal;
use App\Support\SecondFactorPages\StepOutcome;

/**
 * Answer the step after the first factor, for the browser whose handle the call states (docs/design.md
 * SEC-2, SEC-20, API-13, D199, R96, R97, R128): a code from an authenticator app, a recovery code, or the
 * browser's answer to the passkey challenge the step began with.
 *
 * At a sign-in's step a right answer signs the browser in, with both factors, and the answer gives the
 * browser a new handle; the frontend then asks for the one-time code. At a link's step a right answer is
 * kept for that link in the browser's session for a few minutes and nobody is signed in: the frontend
 * goes on to the page that chooses the new password, which sets it and signs the person in. Until a right
 * answer, nothing is issued and no sign-in session exists.
 *
 * The operation keeps its own transactions: each answer is counted against the person before it is
 * checked, outside any transaction, so a wrong guess stays counted when the answer is refused; a recovery
 * code that was right is used whatever follows. A wrong answer is `invalidArgument` naming `answer`, in the words
 * of the way it came, a code's, a recovery code's or a passkey's, since the person chose the way and its
 * words tell nobody anything more, and leaves the sign-in waiting; too many wrong answers are `overLimit`, with
 * the wait in its words. A sign-in in progress that waited too long, or whose person may no longer sign
 * in, is ended and answered `signInRanOut`, as is a link's step whose link no longer works.
 *
 * The same right answer sent again within seconds, under the handle it was first sent with, is the first
 * answer: the browser is signed in to the sign-in session the first started, and nothing is checked,
 * counted or started again. Any other answer under that handle signs nobody in and is counted.
 *
 * While a challenge plugin is on, the call is sent with a passing answer to the challenge of signing in
 * (`readSignInChallenge`), and is refused `challengeNeeded` without one, with the answer neither checked nor counted; where
 * the answer cannot be judged it is refused `unavailable` (SEC-15).
 */
final readonly class AnswerSecondFactorStep
{
    /** The input field a wrong answer is named by. */
    private const string ANSWER_FIELD = 'answer';

    /**
     * @param  StepFlows  $flows  The step's rules, which the server's step pages run as well.
     */
    public function __construct(private StepFlows $flows) {}

    /**
     * Answer it.
     *
     * @param  AnswerSecondFactorStepRequest  $request  The step, the way and the answer, on the browser's session.
     * @return FrontendSignIn|RefusalResponse|Refusal A refusal with code `invalidArgument` naming `answer` for a
     *                                                wrong answer; `overLimit`, with `Retry-After`, while
     *                                                the person's wrong answers are held; `signInRanOut`
     *                                                where the step can no longer be passed; `challengeNeeded` or `unavailable` for the challenge.
     *
     * @throws \RuntimeException When a change of the person's factors holds their lock past the wait.
     * @throws \LogicException When the flow answers a step passed with no state, which it never does.
     */
    public function __invoke(AnswerSecondFactorStepRequest $request): FrontendSignIn|RefusalResponse|Refusal
    {
        $step = $request->step();
        $way = $request->way();
        $ceremony = $way === SecondFactorType::PasskeyOrSecurityKey ? $this->flows->takeCeremony($request, $step) : null;
        $outcome = $this->flows->answer($request, $step, $way, $request->answer(), $ceremony, $request->challengeAnswer());
        if ($outcome->refusal !== null) {
            $refusal = self::refusalOf($outcome);

            return $outcome->waitSeconds > 0 ? new RefusalResponse($refusal, ['Retry-After' => (string) $outcome->waitSeconds]) : $refusal;
        }
        if ($outcome->state === null) {
            throw new \LogicException('A step passed says what comes next.');
        }

        return new FrontendSignIn($outcome->state);
    }

    /**
     * The refusal of an answer that did not pass the step, a wrong answer's field named as the operation's
     * input names it: the step's check names the field of the page's form the way was given in.
     *
     * @param  StepOutcome  $outcome  The outcome, with its refusal.
     *
     * @throws \LogicException When the outcome carries no refusal, which its caller checked it does.
     */
    private static function refusalOf(StepOutcome $outcome): Refusal
    {
        $refusal = $outcome->refusal ?? throw new \LogicException('A step not passed says why.');
        $words = array_values($refusal->fields);
        if ($words === [] || $refusal->code === RefusalCode::ChallengeNeeded) {
            return $refusal;
        }

        return new Refusal($refusal->code, $refusal->message, $refusal->devMessage, [self::ANSWER_FIELD => $words[0]]);
    }
}
