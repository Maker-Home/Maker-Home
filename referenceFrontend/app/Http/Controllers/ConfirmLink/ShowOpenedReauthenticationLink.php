<?php

declare(strict_types=1);

namespace App\Http\Controllers\ConfirmLink;

use App\ApiClient\AuthenticationWay;
use App\Http\Middleware\MarkCacheControl;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Reauthentications;
use App\Services\ConfirmLink\ReauthenticationLinks;
use App\Services\SignIn\SignedInSession;
use App\Support\Admin\ConfirmDialog;
use App\Support\Admin\Face;
use App\Support\ConfirmLink\LandingOutcome;
use App\Support\ConfirmLink\LinkLanding;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /confirm/link` with no secret in its query: the page a reauthentication's emailed link sends the
 * browser on to, the landing's own address with the secret left out ({@see OpenReauthenticationLink}, which
 * draws it) (docs/design.md SEC-59, R91). For a link opened in the browser signed in to the session that
 * asked, it says in the server's own words what is about to be done and has one button, Confirm. The press
 * sends the state of the kept form, with the way {@see AuthenticationWay::EmailedLink} under {@see WAY_FIELD},
 * to the kept form's own address with its method; the dialog's middleware there gives the reauthentication
 * (`answerReauthenticationByLink`) and sends the kept action in the same request. For a page that only read,
 * the press goes to the dialog's own address for a page, `/confirm`. The kept form is the one the dialog keeps
 * for the same reauthentication and the same person ({@see Reauthentications::waitingForReauthentication()}):
 * its state, method and address are derived from it, never from what the browser sent. The person's own record
 * is named as the dialog names it.
 *
 * A link opened in a browser that is not signed in there, or signed in as someone else since, is told to be
 * opened where the person is signed in, and nothing is offered. A link that does not work, a refusal of the
 * API and a landing with no form waiting each say so. It stands outside the signed-in door, since it answers a
 * browser with nobody signed in itself.
 */
final readonly class ShowOpenedReauthenticationLink
{
    /** The field the press sends the way in, as the dialog's answer names it. */
    public const string WAY_FIELD = 'way';

    /** The dialog's own address for a page that only read, which another part serves. */
    public const string PAGE_CONFIRM_PATH = '/confirm';

    /**
     * @param  ReauthenticationLinks  $links  What the landing found.
     * @param  Reauthentications  $reauthentications  The forms that wait for a reauthentication.
     * @param  SignedInSession  $session  Whether anyone is signed in in this browser.
     * @param  CurrentPerson  $person  Who is signed in.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ReauthenticationLinks $links,
        private Reauthentications $reauthentications,
        private SignedInSession $session,
        private CurrentPerson $person,
        private Factory $views,
    ) {}

    /**
     * The page for what the last link's landing found.
     */
    public function __invoke(): Response
    {
        $landing = $this->links->landing();
        if ($landing === null) {
            return $this->page('confirmLink.nothing', [], 404);
        }

        return match ($landing->outcome) {
            LandingOutcome::Elsewhere => $this->elsewhere(),
            LandingOutcome::NotWorking => $this->page('confirmLink.notWorking', [], 422),
            LandingOutcome::Refused => $this->refused($landing),
            LandingOutcome::Opened => $this->opened($landing),
        };
    }

    /**
     * The page with the press, for a link opened by the person signed in now, with their form waiting.
     *
     * @param  LinkLanding  $landing  The opened link.
     */
    private function opened(LinkLanding $landing): Response
    {
        $personId = $this->session->isSignedIn() ? $this->person->id() : null;
        if ($personId === null || $personId !== $landing->personId || $landing->reauthenticationId === null) {
            return $this->elsewhere();
        }
        $waiting = $this->reauthentications->waitingForReauthentication($landing->reauthenticationId);
        if ($waiting === null) {
            return $this->page('confirmLink.nothing', [], 404);
        }
        [$state, $form] = $waiting;
        $face = Face::of($form->path);

        return $this->page('confirmLink.opened', [
            'landing' => $landing,
            'records' => ConfirmDialog::recordsFor($landing->records, $personId),
            'state' => $state,
            'method' => $form->isPage() ? 'POST' : $form->method,
            'face' => $face,
            'address' => $form->isPage() ? self::PAGE_CONFIRM_PATH : $form->path,
            'wayField' => self::WAY_FIELD,
            'way' => AuthenticationWay::EmailedLink->value,
        ], 200, MarkCacheControl::forFace($face));
    }

    /**
     * The page that says to open the link where the person is signed in.
     */
    private function elsewhere(): Response
    {
        return $this->page('confirmLink.elsewhere', [], 409);
    }

    /**
     * The page with the API's refusal to open the link, in its words.
     *
     * @param  LinkLanding  $landing  The refused landing.
     */
    private function refused(LinkLanding $landing): Response
    {
        if ($landing->refusal === null) {
            return $this->page('confirmLink.nothing', [], 404);
        }

        return $this->page('confirmLink.refused', ['face' => Face::Public, 'refusal' => $landing->refusal], AdminResponses::statusOf($landing->refusal));
    }

    /**
     * A page drawn with a status.
     *
     * @param  view-string  $view  The view's name.
     * @param  array<string, mixed>  $data  What it draws.
     * @param  int  $status  The answer's status.
     * @param  array<string, string>  $headers  Its headers.
     */
    private function page(string $view, array $data, int $status, array $headers = []): Response
    {
        return new Response($this->views->make($view, $data)->render(), $status, $headers);
    }
}
