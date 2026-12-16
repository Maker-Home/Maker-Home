<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\ApiClient\FrontendSignIn;
use App\ApiClient\FrontendSignInState;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Enums\SignInRefusal;
use App\Http\Controllers\SignIn\SignInWithPassword;
use App\Services\Admin\AdminFeedback;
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
 * reload sends nothing twice.
 *
 * A result has no address of its own (docs/codingStandards.md, Pages). A press answers a redirect to its
 * form's own page, with what it did kept in the session for that one request, and the page draws it: a
 * link asked for ({@see sent()}), and an address confirmed, put back or confirmed for messages
 * ({@see done()}). A refusal that the link does not work goes back to the form's page too, the link
 * forgotten, and that page draws the one page that says so ({@see notWorking()}); one of this site's own
 * key (`permissionMissing`) is the sign-in form's own page for it, the one page every sign-in page
 * answers it with; any other is shown, in the API's words, on the page the form came from, through the
 * one place a refusal is kept for the next page ({@see AdminFeedback}).
 *
 * The landing draws no page at an address that holds a link's secret: a refusal or a failure is kept for
 * the landing's own address with no query, {@see LinkPaths::LANDING}, which draws the page that says the
 * link does not work with it, a key that may not sign people in included (S-14). A form drawn for another
 * opening than the link open now ({@see OpenedLink::isOpening()}) is sent nowhere: the browser goes to the
 * page of the link that is open, the page of its type, which names it, with a sentence that says nothing
 * was done.
 */
final readonly class LinkPages
{
    /** The session key of what the server said of the link opened in this browser. */
    public const string OPENED = 'signIn.openedLink';

    /** The session key flashed when a form of another opening was sent, for the page drawn after it. */
    public const string OTHER_OPENING = 'signIn.otherOpening';

    /** The session key flashed when a press did what its link is for, for its page drawn after it. */
    public const string DONE = 'signIn.linkDone';

    /** The session key flashed when a link was asked for, for the form's page drawn after it. */
    public const string SENT = 'signIn.linkSent';

    /** The session key flashed when the server said the link does not work, for the form's page drawn after it. */
    public const string NOT_WORKING = 'signIn.linkNotWorking';

    /** The form a landing's refusal is kept for, so the landing's own page tells it from a refusal of its press. */
    public const string LANDING_FORM = 'signInLinkLanding';

    /** What a landing whose call failed is told, on the page that says the link does not work. */
    public const string LANDING_FAILED = 'The member system could not open this link just now. Try again in a minute.';

    /**
     * @param  Session  $session  The browser's session.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show, logging the developer's message.
     * @param  FormOutcome  $outcome  How a press is answered: the one path.
     * @param  Request  $request  The request being answered.
     * @param  Factory  $views  Blade, for the page that says a link does not work and the page of a key that may not sign people in.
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
     * open, which names it, or, with none open, to the landing's own page, which says the link does not
     * work. Nothing is sent to the server.
     */
    public function sentForAnotherOpening(): RedirectResponse
    {
        $open = $this->opened();
        $page = $open === null ? null : LinkPaths::pageOf($open->type);
        if ($page === null) {
            return $this->outcome->showKept(LinkPaths::LANDING);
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
     * Whether the page is drawn after a press that did what its link is for, and so says it is done.
     */
    public function wasDone(): bool
    {
        return $this->session->get(self::DONE) === true;
    }

    /**
     * Whether the page is drawn after a link was asked for from it, and so says one is on its way.
     */
    public function wasSent(): bool
    {
        return $this->session->get(self::SENT) === true;
    }

    /**
     * Whether the page is drawn after the server said the link does not work, and so says so.
     */
    public function notWorkingWasSaid(): bool
    {
        return $this->session->get(self::NOT_WORKING) === true;
    }

    /**
     * Whether the landing's own page is drawn after a landing was refused or failed, and so draws the page
     * that says the link does not work with that refusal, whatever link is open.
     */
    public function landingWasRefused(): bool
    {
        $kept = $this->session->get(AdminFeedback::REFUSAL);

        return AdminFeedback::formOf(is_array($kept) ? $kept : null) === self::LANDING_FORM;
    }

    /**
     * The one page for an emailed link that does not work, whether it was used, ran out, was never sent or
     * is not for this browser (docs/design.md SEC-20, SEC-32), drawn at the address it is asked at. Where the
     * server refused the link for another reason, such as a wait or being out of reach, it shows that
     * refusal in the server's words in place of the sentence. A link refused because this site's key may not
     * sign people in is the sign-in form's own page for it, the one page every sign-in page answers it with.
     */
    public function notWorking(): Response
    {
        $kept = $this->session->get(AdminFeedback::REFUSAL);
        $refusal = AdminFeedback::refusalFrom(is_array($kept) ? $kept : null);
        if ($refusal?->knownCode() === RefusalCode::PermissionMissing) {
            return SignInWithPassword::refused($this->views, SignInRefusal::KeyMayNotSignIn);
        }

        return new Response($this->views->make('signIn.links.linkNotWorking', [
            'refusal' => $refusal,
        ])->render(), 200, ['Cache-Control' => 'no-store']);
    }

    /**
     * Where a landing whose call was refused goes: always a redirect, to the landing's own address with no
     * query, which draws the page that says the link does not work with the refusal in the API's words, or
     * this site's own page for a key that may not sign people in. A link that does not work is forgotten.
     *
     * @param  Refusal  $refusal  The API's refusal of `openSignInLink`.
     */
    public function landingRefused(Refusal $refusal): RedirectResponse
    {
        $shown = $this->refusals->forPerson($refusal, 'openSignInLink');
        if ($shown->knownCode() !== RefusalCode::LinkNotWorking) {
            return $this->outcome->refusedShown($this->request, $shown, self::LANDING_FORM, LinkPaths::LANDING, []);
        }
        $this->forget();

        return $this->outcome->showKept(LinkPaths::LANDING);
    }

    /**
     * Where a landing whose call failed goes: the landing's own address with no query, which draws the page
     * that says the link does not work, with the words that say to try again.
     */
    public function landingFailed(): RedirectResponse
    {
        return $this->outcome->refusedShown($this->request, new ShownRefusal(RefusalCode::Unavailable->value, self::LANDING_FAILED), self::LANDING_FORM, LinkPaths::LANDING, []);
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
     * Where a press of a link that signs nobody in goes, once the server did what it is for: back to the
     * link's page, which says it is done, kept for that one request. The link is forgotten, as it is used.
     *
     * @param  string  $page  The link's page, one of {@see LinkPaths}.
     */
    public function done(string $page): RedirectResponse
    {
        $this->forget();
        $this->session->flash(self::DONE, true);

        return $this->outcome->showKept($page);
    }

    /**
     * Where a request for a link goes once the server took it: back to the form's page, which says what
     * every request is told, kept for that one request. It is the same whether or not the address is on
     * file (docs/design.md SEC-16).
     *
     * @param  string  $page  The form's page, one of {@see LinkPaths}.
     */
    public function sent(string $page): RedirectResponse
    {
        $this->session->flash(self::SENT, true);

        return $this->outcome->showKept($page);
    }

    /**
     * The page a refusal leads to: back to the page the form came from, which says the link does not
     * work, for `linkNotWorking`, with the link forgotten; the sign-in form's page for a key that may not sign people in, for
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
            $this->session->flash(self::NOT_WORKING, true);

            return $this->outcome->showKept($backTo);
        }

        return $this->outcome->refusedShown($this->request, $shown, $form, $backTo, $typed);
    }
}
