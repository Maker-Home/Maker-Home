<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\ApiClient\AnswerSecondFactorStepRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\AuthenticationWay;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SecondFactorStepType;
use App\ApiClient\UnexpectedAnswer;
use App\Enums\PageReason;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\ChallengePages;
use App\Services\SignIn\SecondFactorStepPage;
use App\Support\Admin\FormInput;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /sign-in/second-factor`: pass the person's second factor on to the step (docs/design.md SEC-2,
 * SEC-59, D199, `answerSecondFactorStep`): the form's `step`, the `way` exactly as the step offered it
 * and the `answer` as typed, or as the browser's passkey call gave it.
 *
 * The answer is a secret: it goes to the server in the body of the call and is kept nowhere here, put
 * in no session and drawn on no page. The browser is sent on only on the state the answer gives: to
 * finish the sign-in when it is signed in, to the new password page for a link that needs one.
 * Anything else draws the step again with its fields empty: a refusal in the server's words above it,
 * and for a sign-in that ran out, or a form that names no step, the page that says to start again.
 */
#[RespondsWith(PageReason::SignInSecret)]
final readonly class AnswerSecondFactorStep
{
    /** What a form that names no step is answered with: the page to start again. */
    public const string NO_STEP = 'This sign-in step is not open. Start again.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  SecondFactorStepPage  $page  The step's page.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     */
    public function __construct(
        private ApiClient $api,
        private SecondFactorStepPage $page,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * Answer the step.
     *
     * @param  Request  $request  The form.
     *
     * @throws UnexpectedAnswer When the API answers outside its contract.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $step = SecondFactorStepType::tryFrom(FormInput::text($request, 'step'));
        if ($step === null) {
            return $this->page->stopped(new ShownRefusal(RefusalCode::NotFound->value, self::NO_STEP), SecondFactorStepType::SignIn);
        }
        $way = AuthenticationWay::tryFrom(FormInput::text($request, 'way'));
        if ($way === null) {
            return $this->page->draw($request, $step);
        }
        $answered = $this->api->answerSecondFactorStep(new AnswerSecondFactorStepRequest($step, $way, FormInput::text($request, 'answer'), ChallengePages::answer($request)));
        if ($answered instanceof Refusal) {
            $refused = $this->refusals->forPerson($answered, 'answerSecondFactorStep');

            return $refused->knownCode() === RefusalCode::SignInRanOut
                ? $this->page->stopped($refused, $step)
                : $this->page->draw($request, $step, $refused, $way);
        }
        $next = SecondFactorStepPage::nextUrl($answered->state);

        return $next !== null ? SecondFactorStepPage::sendOn($next) : $this->page->draw($request, $step);
    }
}
