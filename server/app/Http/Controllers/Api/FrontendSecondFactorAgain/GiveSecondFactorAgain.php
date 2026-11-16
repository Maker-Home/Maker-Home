<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSecondFactorAgain;

use App\Enums\FrontendSignIn\AuthenticationWay;
use App\Enums\SecondFactor\SecondFactorType;
use App\Http\Requests\FrontendSecondFactorAgain\GiveSecondFactorAgainRequest;
use App\Services\SecondFactorPages\AgainFlows;
use App\Support\Api\RefusalResponse;
use App\Support\Refusal;
use App\Support\SecondFactorPages\AgainOutcome;
use App\Support\SecondFactorPages\KeptInBrowser;

/**
 * Give the second factor again on a first-party frontend (docs/design.md SEC-21, SEC-2, R127, R128): a
 * code from an authenticator app, a recovery code, or the browser's answer to the passkey challenge that
 * beginning the step made, which brings a role's powers that have paused back on the sign-in session the
 * browser is signed in to. On a developer's machine the sample admin gives the password instead, which
 * records the development sign-in again.
 *
 * A guess is counted before it is checked and the count stands when the answer is refused, so the
 * operation keeps its own transactions. A wrong answer is `malformed` naming `answer`, in the words of
 * the way it was given, since the person chose the way and naming it tells nobody anything; past the free
 * wrong answers a right one waits too, and is `overLimit`. A
 * right answer sent twice within seconds is one answer. A password from anyone but the sample admin of a
 * developer's machine is `notFound`.
 */
final readonly class GiveSecondFactorAgain
{
    /**
     * @param  AgainFlows  $flows  Checks the answer and records it, the one rule of the server's step page too.
     */
    public function __construct(private AgainFlows $flows) {}

    /**
     * Give it.
     *
     * @param  GiveSecondFactorAgainRequest  $request  The way and the answer, with the browser's session the handle names.
     * @return RefusalResponse|Refusal|null Nothing once it is given; a refusal with code `malformed`,
     *                                      `overLimit`, with `Retry-After` for a wait after wrong answers,
     *                                      or `notFound`.
     *
     * @throws \LogicException When the flow answers neither that it was given nor why not.
     */
    public function __invoke(GiveSecondFactorAgainRequest $request): RefusalResponse|Refusal|null
    {
        $way = $request->way();
        $outcome = $way === AuthenticationWay::Password
            ? $this->flows->byPassword($request, $request->answer())
            : $this->flows->give($request, self::typeOf($way), $request->answer(), $way === AuthenticationWay::PasskeyOrSecurityKey ? KeptInBrowser::takeCeremony($request->session(), AgainFlows::STEP) : null);

        if ($outcome->given) {
            return null;
        }
        $refusal = self::asAnswered($outcome);

        return $outcome->waitSeconds > 0 ? new RefusalResponse($refusal, ['Retry-After' => (string) $outcome->waitSeconds]) : $refusal;
    }

    /**
     * The second factor a way answers with.
     *
     * @param  AuthenticationWay  $way  A way that is a second factor.
     *
     * @throws \LogicException For a way that is not one, which the input never lets through.
     */
    private static function typeOf(AuthenticationWay $way): SecondFactorType
    {
        return SecondFactorType::tryFrom($way->value) ?? throw new \LogicException("The way {$way->value} is not a second factor.");
    }

    /**
     * The flow's refusal, its words about what was typed told of the field the answer was sent in.
     *
     * @param  AgainOutcome  $outcome  The flow's outcome, not given.
     *
     * @throws \LogicException When the outcome carries no refusal.
     */
    private static function asAnswered(AgainOutcome $outcome): Refusal
    {
        $refusal = $outcome->refusal ?? throw new \LogicException('The flow answered neither that the factor was given nor why not.');
        $words = array_values($refusal->fields);
        if ($words === []) {
            return $refusal;
        }

        return new Refusal($refusal->code, $refusal->message, $refusal->devMessage, ['answer' => $words[0]]);
    }
}
