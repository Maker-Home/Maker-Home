<?php

declare(strict_types=1);

namespace App\Http\Controllers\ConfirmLink;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Services\ConfirmLink\ProofLinks;
use App\Support\Admin\Face;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use App\Support\ConfirmLink\LinkWaitingForm;
use App\Support\LocalPath;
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
 * The dialog sends the proof's id and, of the kept form the proof is for, the state it waits under, its
 * method and its own address, each under the field named here. None is a secret, and none is trusted
 * beyond where it leads: the address must be a path on the frontend, the API answers a proof that is not
 * the signed-in person's as not found, and the press on the link's page sends the state back to the kept
 * form's address, where the dialog's middleware gives the proof only for the form kept under that state,
 * for that person, at that address. The form is kept here by the proof's id ({@see ProofLinks}) so the
 * page the link opens can find it, which may be in another tab.
 *
 * The state travels under a name of its own here, never the dialog's state field, which the dialog's
 * middleware reads on every request that sends it.
 */
final readonly class RequestProofLink
{
    /** The field the dialog sends the proof's id in. */
    public const string PROOF_FIELD = 'freshProofId';

    /** The field the dialog sends the state of the kept form in. */
    public const string STATE_FIELD = 'formState';

    /** The field the dialog sends the kept form's method in. */
    public const string METHOD_FIELD = 'formMethod';

    /** The field the dialog sends the kept form's own address in, a path on the frontend. */
    public const string PATH_FIELD = 'formPath';

    /** What a proof's id looks like: the API's random ids. */
    private const string ID_PATTERN = '/^[A-Za-z0-9]{22,64}$/';

    /**
     * @param  ApiClient  $api  The API, which sends the link.
     * @param  CurrentPerson  $person  Who asks, whom the kept form belongs to.
     * @param  ProofLinks  $links  Where the form is kept for the link's page.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $person,
        private ProofLinks $links,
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
        $proofId = FormInput::filled($request, self::PROOF_FIELD);
        $method = strtoupper(FormInput::filled($request, self::METHOD_FIELD) ?? '');
        $path = FormInput::filled($request, self::PATH_FIELD);
        $face = Face::of($path !== null && LocalPath::is($path) ? $path : null);
        $personId = $this->person->id();
        if ($personId === null) {
            return $this->refused($face, ShownRefusal::of(PortalRefusals::unreadable()));
        }
        $form = LinkWaitingForm::fromStored([
            'freshProofId' => $proofId,
            'state' => FormInput::filled($request, self::STATE_FIELD),
            'method' => $method,
            'path' => $path,
            'personId' => $personId,
        ]);
        if ($form === null || preg_match(self::ID_PATTERN, $form->freshProofId) !== 1) {
            return new Response($this->views->make('confirmLink.nothing')->render(), 400);
        }
        $sent = $this->api->sendFreshProofLink($form->freshProofId);
        if ($sent instanceof Refusal) {
            return $this->refused($face, $this->refusals->forPerson($sent, 'sendFreshProofLink'));
        }
        $this->links->keepWaiting($form);

        return new Response($this->views->make('confirmLink.sent', ['form' => $form, 'face' => $face])->render());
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
