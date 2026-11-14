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
use App\Services\Api\RefusalsForPeople;
use App\Support\SignIn\LinkPaths;
use App\Support\SignIn\OpenedLink;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * What the pages of an emailed link keep between them, and where each sends the browser once the API
 * has answered (docs/design.md SEC-20, SEC-32, D199).
 *
 * What the server said of the link opened in this browser is kept in the session under one key
 * ({@see OpenedLink}), from its landing until a press signs the browser in or the server says the link
 * does not work. No secret is ever kept: a link's secret, a password and an address's answer pass in the
 * body of one call and nowhere else. Every answer is a 303, so a reload sends nothing twice. A refusal
 * that the link does not work leads to the one page that says so; one of this site's own key
 * (`permissionMissing`) is the sign-in form's own page for it, the one page every sign-in page answers it
 * with; any other is shown, in the API's words, on the page the form came from, through the one place a
 * refusal is kept for the next page ({@see AdminFeedback}).
 */
final readonly class LinkPages
{
    /** The session key of what the server said of the link opened in this browser. */
    public const string OPENED = 'signIn.openedLink';

    /**
     * @param  Session  $session  The browser's session.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show, logging the developer's message.
     * @param  AdminFeedback  $feedback  Where a refusal is kept for the next page.
     * @param  Factory  $views  Blade, for the page of a key that may not sign people in.
     */
    public function __construct(
        private Session $session,
        private RefusalsForPeople $refusals,
        private AdminFeedback $feedback,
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

        return new RedirectResponse(LinkPaths::after($answer), 303);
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
     */
    public function refused(Refusal $refusal, string $operation, string $backTo, ?string $form = null): RedirectResponse|Response
    {
        $shown = $this->refusals->forPerson($refusal, $operation);
        if ($shown->knownCode() === RefusalCode::PermissionMissing) {
            return SignInWithPassword::refused($this->views, SignInRefusal::KeyMayNotSignIn);
        }
        if ($shown->knownCode() === RefusalCode::LinkNotWorking) {
            $this->forget();

            return new RedirectResponse(LinkPaths::LINK_NOT_WORKING, 303);
        }
        $this->feedback->refused($shown, $form);

        return new RedirectResponse($backTo, 303);
    }
}
