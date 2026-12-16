<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\ApiClient\SecondFactorStepType;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Api\BrowserHandle;
use App\Services\SignIn\SecondFactorStepPage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /sign-in/second-factor?step=signIn|link`: the step after the first factor (docs/design.md SEC-2,
 * SEC-59, D199), for a sign-in whose password was right or for a link that was pressed, in this browser.
 * The step is begun at the server each time the page is drawn ({@see SecondFactorStepPage}). Anyone may
 * open it: the server says whether this browser has a step waiting. A browser that holds no handle has
 * nothing waiting there, so it is sent to start again and the server is asked nothing (SEC-7, SEC-55).
 */
final readonly class ShowSecondFactorStep
{
    /**
     * @param  SecondFactorStepPage  $page  The step's page.
     * @param  BrowserHandle  $handle  Whether the browser holds a handle.
     */
    public function __construct(
        private SecondFactorStepPage $page,
        private BrowserHandle $handle,
    ) {}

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
        $type = is_string($step) ? SecondFactorStepType::tryFrom($step) : null;
        if ($type === null) {
            throw new NotFoundHttpException;
        }
        if ($this->handle->current() === null) {
            return SecondFactorStepPage::sendOn(SecondFactorStepPage::START_AGAIN);
        }

        return $this->page->draw($request, $type);
    }
}
