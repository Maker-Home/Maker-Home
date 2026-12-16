<?php

declare(strict_types=1);

namespace App\Http\Controllers\ConfirmLink;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Http\Middleware\MarkCacheControl;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Reauthentications;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Face;
use App\Support\Admin\FormInput;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /confirm/link-request`: the press of "Email me a link" in the dialog that asks a person to confirm
 * it is them, for a person whose only reauthentication is an emailed link (docs/design.md SEC-59, `sendReauthenticationLink`).
 * The API sends the link to the person's sign-in address; it lands on this frontend at `/confirm/link`,
 * to be opened in this browser. The page that answers says so, and offers to send another.
 *
 * The dialog sends the reauthentication's id alone. What it is for, the kept form's state, method and address, is
 * derived from the form the dialog keeps for that reauthentication and that person ({@see Reauthentications::waitingForReauthentication()}),
 * never read from what the browser sends, so the page the link opens, which may be in another tab, finds
 * it the same way. A reauthentication nothing of the person's waits for is sent no link.
 */
#[RespondsWith(PageReason::ConfirmItIsYou)]
final readonly class RequestReauthenticationLink
{
    /** The field the dialog sends the reauthentication's id in. */
    public const string REAUTHENTICATION_FIELD = 'reauthenticationId';

    /**
     * @param  ApiClient  $api  The API, which sends the link.
     * @param  CurrentPerson  $person  Who asks, whom the kept form belongs to.
     * @param  Reauthentications  $reauthentications  The form kept for the reauthentication.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $person,
        private Reauthentications $reauthentications,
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
        $reauthenticationId = FormInput::filled($request, self::REAUTHENTICATION_FIELD);
        $waiting = $reauthenticationId === null ? null : $this->reauthentications->waitingForReauthentication($reauthenticationId);
        if ($reauthenticationId === null || $waiting === null) {
            return new Response($this->views->make('confirmLink.nothing')->render(), 404);
        }
        $face = Face::of($waiting[1]->path);
        $sent = $this->api->sendReauthenticationLink($reauthenticationId);
        if ($sent instanceof Refusal) {
            return $this->refused($face, $this->refusals->forPerson($sent, 'sendReauthenticationLink'));
        }

        return new Response($this->views->make('confirmLink.sent', ['reauthenticationId' => $reauthenticationId, 'face' => $face])->render(), 200, MarkCacheControl::forFace($face));
    }

    /**
     * The page that shows a refusal to send the link, in the API's words.
     *
     * @param  Face  $face  The face of the kept form, whose layout the page is drawn in.
     * @param  ShownRefusal  $refusal  The refusal.
     */
    private function refused(Face $face, ShownRefusal $refusal): Response
    {
        return new Response($this->views->make('confirmLink.refused', ['face' => $face, 'refusal' => $refusal])->render(), AdminResponses::statusOf($refusal), MarkCacheControl::forFace($face));
    }
}
