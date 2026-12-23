<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reauthentication;

use App\Enums\PageReason;
use App\Services\Admin\ConfirmResponses;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\ConfirmOutcome;
use App\Support\Admin\PendingReauthentication;
use App\Support\Admin\RespondsWith;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `POST /confirm`: the answer of the reauthentication dialog drawn over a page that only reads (SEC-59,
 * SEC-21).
 *
 * It gives the reauthentication or the second factor again ({@see Reauthentications::answer()}) and opens
 * the page again, so the person reads it with no further press. A wrong answer draws the page with the
 * dialog again. Only a page waits for this address: a form's answer goes to the form's own address.
 */
#[RespondsWith(PageReason::ConfirmItIsYou)]
final readonly class ConfirmPage
{
    /**
     * @param  Reauthentications  $reauthentications  The page that waits.
     * @param  ConfirmResponses  $responses  The pages for an answer not given.
     */
    public function __construct(
        private Reauthentications $reauthentications,
        private ConfirmResponses $responses,
    ) {}

    /**
     * Give the answer and open the page.
     *
     * @param  Request  $request  The answer, with the state.
     */
    public function __invoke(Request $request): Response
    {
        $state = $request->request->get(Reauthentications::STATE_FIELD);
        $outcome = $this->reauthentications->answer(is_string($state) ? $state : '', $request);

        if ($outcome instanceof PendingReauthentication) {
            $outcome = ConfirmOutcome::NothingWaits;
        }

        return $outcome instanceof ConfirmOutcome ? $this->responses->to($outcome) : $outcome;
    }
}
