<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\ApiClient\SecondFactorStepKind;
use App\ApiClient\UnexpectedAnswer;
use App\Services\SignIn\SecondFactorStepPage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /signIn/secondFactor?step=signIn|link`: the step after the first factor (docs/design.md SEC-2,
 * SEC-59, D199), for a sign-in whose password was right or for a link that was pressed, in this browser.
 * The step is begun at the server each time the page is drawn ({@see SecondFactorStepPage}). Anyone may
 * open it: the server says whether this browser has a step waiting.
 */
final readonly class ShowSecondFactorStep
{
    /**
     * @param  SecondFactorStepPage  $page  The step's page.
     */
    public function __construct(private SecondFactorStepPage $page) {}

    /**
     * The page, or the browser sent on where the step's state says.
     *
     * @param  Request  $request  The request; `step` names the step.
     *
     * @throws NotFoundHttpException When `step` names no step.
     * @throws UnexpectedAnswer When the API answers outside its contract.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $step = $request->query('step');
        $kind = is_string($step) ? SecondFactorStepKind::tryFrom($step) : null;
        if ($kind === null) {
            throw new NotFoundHttpException;
        }

        return $this->page->draw($request, $kind);
    }
}
