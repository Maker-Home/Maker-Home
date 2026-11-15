<?php

declare(strict_types=1);

namespace App\Http\Controllers\ConfirmLink;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FreshProofs;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Face;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /confirm/linkRequest`: the press of "Email me a link" in the dialog that asks a person to confirm
 * it is them, for a person whose only proof is an emailed link (docs/design.md SEC-59, `sendFreshProofLink`).
 * The API sends the link to the person's sign-in address; it lands on this frontend at `/confirm/link`,
 * to be opened in this browser. The page that answers says so, and offers to send another.
 *
 * The dialog sends the proof's id alone. What it is for, the kept form's state, method and address, is
 * derived from the form the dialog keeps for that proof and that person ({@see FreshProofs::waitingForProof()}),
 * never read from what the browser sends, so the page the link opens, which may be in another tab, finds
 * it the same way. A proof nothing of the person's waits for is sent no link.
 */
final readonly class RequestProofLink
{
    /** The field the dialog sends the proof's id in. */
    public const string PROOF_FIELD = 'freshProofId';

    /**
     * @param  ApiClient  $api  The API, which sends the link.
     * @param  CurrentPerson  $person  Who asks, whom the kept form belongs to.
     * @param  FreshProofs  $proofs  The form kept for the proof.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $person,
        private FreshProofs $proofs,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * Send the link, and say it was sent.
     *
     * @param  Request  $request  The dialog's press.
     */
    public function __invoke(Request $request): Response
    {
        if ($this->person->id() === null) {
            return $this->refused(Face::Public, ShownRefusal::of(PortalRefusals::unreadable()));
        }
        $proofId = FormInput::filled($request, self::PROOF_FIELD);
        $waiting = $proofId === null ? null : $this->proofs->waitingForProof($proofId);
        if ($proofId === null || $waiting === null) {
            return new Response($this->views->make('confirmLink.nothing')->render(), 404);
        }
        $face = Face::of($waiting[1]->path);
        $sent = $this->api->sendFreshProofLink($proofId);
        if ($sent instanceof Refusal) {
            return $this->refused($face, $this->refusals->forPerson($sent, 'sendFreshProofLink'));
        }

        return new Response($this->views->make('confirmLink.sent', ['proofId' => $proofId, 'face' => $face])->render());
    }

    /**
     * The page that shows a refusal to send the link, in the API's words.
     *
     * @param  Face  $face  The face of the kept form, whose layout the page is drawn in.
     * @param  ShownRefusal  $refusal  The refusal.
     */
    private function refused(Face $face, ShownRefusal $refusal): Response
    {
        return new Response($this->views->make('confirmLink.refused', ['face' => $face, 'refusal' => $refusal])->render(), AdminAnswers::statusOf($refusal));
    }
}
