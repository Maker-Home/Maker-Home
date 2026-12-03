<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\ApiClient\FrontendSignIn;
use App\ApiClient\FrontendSignInState;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Enums\SignInRefusal;
use App\Http\Controllers\SignIn\SignInWithPassword;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use App\Support\SignIn\LinkPaths;
use App\Support\SignIn\OpenedLink;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * What the pages of an emailed link keep between them, and where each sends the browser once the API
 * has answered (docs/design.md API-13, SEC-20, SEC-32, D199).
 *
 * What the server said of the link opened in this browser is kept in the session under one key
 * ({@see OpenedLink}), from its landing until a press signs the browser in or does what the link is
 * for, or the server says the link does not work. No secret is ever kept: a link's secret, a password
 * and an address's answer pass in the body of one call and nowhere else. Every answer is a 303, so a
 * reload sends nothing twice. A refusal
 * that the link does not work leads to the one page that says so; one of this site's own key
 * (`permissionMissing`) is the sign-in form's own page for it, the one page every sign-in page answers it
 * with; any other is shown, in the API's words, on the page the form came from, through the one place a
 * refusal is kept for the next page ({@see AdminFeedback}).
 *
 * The landing draws no page whatever happens, so no page is drawn at an address that holds a link's
 * secret: a refusal or a failure is kept for the page that says the link does not work, which draws it,
 * a key that may not sign people in included (S-14). A form drawn for another opening than the link open
 * now ({@see OpenedLink::isOpening()}) is sent nowhere: the browser goes to the page of the link that is
 * open, the page of its type, which names it, with a sentence that says nothing was done.
 */
final readonly class LinkPages
{
    /** The session key of what the server said of the link opened in this browser. */
    public const string OPENED = 'signIn.openedLink';

    /** The session key flashed when a form of another opening was sent, for the page drawn after it. */
    public const string OTHER_OPENING = 'signIn.otherOpening';

    /** What a landing whose call failed is told, on the page that says the link does not work. */
    public const string LANDING_FAILED = 'The member system could not open this link just now. Try again in a minute.';

    /**
     * @param  Session  $session  The browser's session.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show, logging the developer's message.
     * @param  FormOutcome  $outcome  How a press is answered: the one path.
     * @param  Request  $request  The request being answered.
     * @param  Factory  $views  Blade, for the page of a key that may not sign people in.
     */
    public function __construct(
        private Session $session,
        private RefusalsForPeople $refusals,
        private FormOutcome $outcome,
        private Request $request,
        private Factory $views,
    ) {}

    /**
     * Keep what the server said of the link this browser opened, in place of any opened before.
     *
     * @param  OpenedLink  $opened  What it said.
     */
    public function keep(OpenedLink $opened): void
    {
        $this->session->put(self::OPENED, $opened->toArray());
    }

    /**
     * What the server said of the link this browser opened.
     *
     * @return ?OpenedLink Null when no link was opened in this browser, or its sign-in is done.
     */
    public function opened(): ?OpenedLink
    {
        $kept = $this->session->get(self::OPENED);

        return is_array($kept) ? OpenedLink::fromStored($kept) : null;
    }

    /**
     * Forget the link this browser opened.
     */
    public function forget(): void
    {
        $this->session->forget(self::OPENED);
    }

    /**
     * Where a form drawn for another opening than the link open now goes: to the page of the link that is
     * open, which names it, or, with none open, to the page that says the link does not work. Nothing is
     * sent to the server.
     */
    public function sentForAnotherOpening(): RedirectResponse
    {
        $open = $this->opened();
        if ($open === null) {
            return $this->outcome->showKept(LinkPaths::LINK_NOT_WORKING);
        }
        $page = LinkPaths::pageOf($open->type);
        if ($page === null) {
            return $this->outcome->showKept(LinkPaths::LINK_NOT_WORKING);
        }
        $this->session->flash(self::OTHER_OPENING, true);

        return $this->outcome->showKept($page);
    }

    /**
     * Whether the page is drawn after a form of another opening was sent, and so says nothing was done.
     */
    public function anotherOpeningWasSent(): bool
    {
        return $this->session->get(self::OTHER_OPENING) === true;
    }

    /**
     * Where a landing whose call was refused goes: always a redirect, to the page that says the link does
     * not work, which shows the refusal in the API's words, or this site's own page for a key that may not
     * sign people in. A link that does not work is forgotten.
     *
     * @param  Refusal  $refusal  The API's refusal of `openSignInLink`.
     */
    public function landingRefused(Refusal $refusal): RedirectResponse
    {
        $shown = $this->refusals->forPerson($refusal, 'openSignInLink');
        if ($shown->knownCode() !== RefusalCode::LinkNotWorking) {
            return $this->outcome->refusedShown($this->request, $shown, null, LinkPaths::LINK_NOT_WORKING, []);
        }
        $this->forget();

        return $this->outcome->showKept(LinkPaths::LINK_NOT_WORKING);
    }

    /**
     * Where a landing whose call failed goes: the page that says the link does not work, with the words
     * that say to try again.
     */
    public function landingFailed(): RedirectResponse
    {
        return $this->outcome->refusedShown($this->request, new ShownRefusal(RefusalCode::Unavailable->value, self::LANDING_FAILED), null, LinkPaths::LINK_NOT_WORKING, []);
    }

    /**
     * The page a press of the link or a password set from it leads to. Once the browser is signed in,
     * the link is forgotten.
     *
     * @param  FrontendSignIn  $answer  The answer of the step.
     */
    public function next(FrontendSignIn $answer): RedirectResponse
    {
        if ($answer->state === FrontendSignInState::SignedIn) {
            $this->forget();
        }

        return $this->outcome->showKept(LinkPaths::after($answer));
    }

    /**
     * The page a press of a link that signs nobody in leads to, once the server did what it is for: the
     * page that says it is done. The link is forgotten, as it is used.
     *
     * @param  string  $done  The page that says it is done, one of {@see LinkPaths}.
     */
    public function done(string $done): RedirectResponse
    {
        $this->forget();

        return $this->outcome->showKept($done);
    }

    /**
     * The page a refusal leads to: the page that says the link does not work, for `linkNotWorking`,
     * with the link forgotten; the sign-in form's page for a key that may not sign people in, for
     * `permissionMissing` ({@see SignInWithPassword::refused()}); else back to the page the form came
     * from, with the refusal shown there.
     *
     * @param  Refusal  $refusal  The API's refusal.
     * @param  string  $operation  The operation that refused, for the log.
     * @param  string  $backTo  The page the form came from.
     * @param  ?string  $form  The form it answered, on a page of several; null for the page's one.
     * @param  array<string, mixed>  $typed  What is put back in the form, never a secret.
     */
    public function refused(Refusal $refusal, string $operation, string $backTo, ?string $form = null, array $typed = []): RedirectResponse|Response
    {
        $shown = $this->refusals->forPerson($refusal, $operation);
        if ($shown->knownCode() === RefusalCode::PermissionMissing) {
            return SignInWithPassword::refused($this->views, SignInRefusal::KeyMayNotSignIn);
        }
        if ($shown->knownCode() === RefusalCode::LinkNotWorking) {
            $this->forget();

            return $this->outcome->showKept(LinkPaths::LINK_NOT_WORKING);
        }

        return $this->outcome->refusedShown($this->request, $shown, $form, $backTo, $typed);
    }
}
