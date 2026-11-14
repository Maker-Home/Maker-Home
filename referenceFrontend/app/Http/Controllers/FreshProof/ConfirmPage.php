<?php

declare(strict_types=1);

namespace App\Http\Controllers\FreshProof;

use App\Services\Admin\ConfirmAnswers;
use App\Services\Admin\FreshProofs;
use App\Support\Admin\ConfirmOutcome;
use App\Support\Admin\PendingProof;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `POST /confirm`: the answer of the dialog drawn over a page that only reads (docs/design.md SEC-59,
 * SEC-21). It gives the proof or the second factor again ({@see FreshProofs::answer()}) and opens the
 * page again, so the person reads it with no further press. A wrong answer draws the page with the
 * dialog again. Only a page waits for this address: a form's answer goes to the form's own address.
 */
final readonly class ConfirmPage
{
    /**
     * @param  FreshProofs  $proofs  The page that waits.
     * @param  ConfirmAnswers  $answers  The pages for an answer not given.
     */
    public function __construct(
        private FreshProofs $proofs,
        private ConfirmAnswers $answers,
    ) {}

    /**
     * Give the answer and open the page.
     *
     * @param  Request  $request  The answer, with the state.
     */
    public function __invoke(Request $request): Response
    {
        $state = $request->request->get(FreshProofs::STATE_FIELD);
        $outcome = $this->proofs->answer(is_string($state) ? $state : '', $request);

        if ($outcome instanceof PendingProof) {
            $outcome = ConfirmOutcome::NothingWaits;
        }

        return $outcome instanceof ConfirmOutcome ? $this->answers->to($outcome) : $outcome;
    }
}
