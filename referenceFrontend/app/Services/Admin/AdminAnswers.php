<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * How an admin screen answers the browser after it has called the API (docs/design.md API-3, SEC-59).
 *
 * A page whose operation was refused shows the refusal in the API's own words, in the admin layout,
 * under a status that fits it. An action that was refused goes back to its form with the refusal and
 * the fields as they were typed, so each field at fault is marked on its field; an action that needs a
 * fresh proof goes to the frontend's page that leads to the server's proof page ({@see FreshProofs}). An action that was done goes
 * on to the page it names, with a sentence that says so. What is shown once, a secret the API made, is
 * never handed through here: a screen draws it in the answer to the action itself.
 */
final readonly class AdminAnswers
{
    /** The session key of the refusal an action brings back to its form. */
    public const string REFUSAL = 'admin.refusal';

    /** The session key of the sentence that says an action was done. */
    public const string DONE = 'admin.done';

    /**
     * @param  Factory  $views  Blade.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what a person sees.
     * @param  FreshProofs  $proofs  Asks for a fresh proof.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  UrlGenerator  $urls  The frontend's page that leads to the proof.
     */
    public function __construct(
        private Factory $views,
        private RefusalsForPeople $refusals,
        private FreshProofs $proofs,
        private Redirector $redirect,
        private UrlGenerator $urls,
    ) {}

    /**
     * A page whose operation was refused.
     *
     * @param  Refusal  $refusal  The API's refusal.
     * @param  string  $operationId  The operation that refused, for the log.
     * @param  string  $title  The page's title.
     */
    public function refusedPage(Refusal $refusal, string $operationId, string $title): Response
    {
        $shown = $this->refusals->forPerson($refusal, $operationId);

        return new Response($this->views->make('admin.refused', ['title' => $title, 'refusal' => $shown])->render(), self::statusOf($shown));
    }

    /**
     * An action that was refused: to the proof page when the API asks for a fresh proof, and otherwise
     * back to the form with the refusal.
     *
     * @param  Refusal  $refusal  The API's refusal.
     * @param  string  $operationId  The operation that refused.
     * @param  array<string, string>  $pathParameters  Its path parameters, by name, which a proof names.
     * @param  Request  $request  The form the person sent.
     */
    public function actionRefused(Refusal $refusal, string $operationId, array $pathParameters, Request $request): RedirectResponse
    {
        if ($refusal->error->code === RefusalCode::FreshProofNeeded->value) {
            $state = $this->proofs->ask($operationId, $pathParameters, $request);
            if (is_string($state)) {
                return new RedirectResponse($this->urls->route('freshProof.show', ['state' => $state]), 303);
            }
            $refusal = $state;
            $operationId = 'requestFreshProof';
        }

        return $this->back($this->refusals->forPerson($refusal, $operationId), $request);
    }

    /**
     * Back to the form the request came from, with a refusal and the fields as they were typed: for a
     * form sent again after a fresh proof, the page it was first sent from.
     *
     * @param  ShownRefusal  $refusal  What to show.
     * @param  Request  $request  The form the person sent.
     */
    public function back(ShownRefusal $refusal, Request $request): RedirectResponse
    {
        $input = $request->request->all();
        unset($input['_token'], $input['_method']);
        $from = FreshProofs::resumedFrom($request);

        return ($from === null ? $this->redirect->back() : $this->redirect->to($from))->withInput($input)->with(self::REFUSAL, $refusal);
    }

    /**
     * On to a page once an action was done, with the sentence that says so.
     *
     * @param  string  $address  The page.
     * @param  string  $sentence  What was done, for the person.
     */
    public function done(string $address, string $sentence): RedirectResponse
    {
        return $this->redirect->to($address)->with(self::DONE, $sentence);
    }

    /**
     * The status a refused page is answered with.
     *
     * @param  ShownRefusal  $refusal  The refusal.
     */
    public static function statusOf(ShownRefusal $refusal): int
    {
        return match ($refusal->knownCode()) {
            RefusalCode::NoCredential => 401,
            RefusalCode::PermissionMissing, RefusalCode::ScopeExcludes, RefusalCode::SecondFactorNeeded, RefusalCode::FreshProofNeeded => 403,
            RefusalCode::NotFound => 404,
            RefusalCode::OverLimit => 429,
            RefusalCode::Unavailable => 503,
            RefusalCode::Unexpected => 502,
            default => 422,
        };
    }
}
