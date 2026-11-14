<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Enums\SignInPages\LinkKind;
use App\Enums\SignInPages\SecurityChange;
use App\Http\Requests\SignInPages\PressRequest;
use App\Models\SignInPages\SignInLink;
use App\Services\SignInPages\SignInLinks;
use App\Services\SignInPages\SignIns;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SignInPages\OpenedLink;
use App\Support\SignInPages\SecurityLinkMark;
use App\Support\SignInPages\SignInPagesAddresses;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;
use Psr\Clock\ClockInterface;

/**
 * The page an emailed security proof's link opens (docs/design.md SEC-59, R91): it says which one change
 * the press allows, and the press allows it, only in the browser signed in to the sign-in session that
 * asked for the link. The press uses the link up and leaves its mark in that browser
 * ({@see SecurityLinkMark}), and the browser goes back to the page where the change is made. Pressed in
 * any other browser it allows nothing and the link is left as it was.
 */
final readonly class SecurityProofPage extends SignInPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SignInLinks  $links  The link the browser opened.
     * @param  SignIns  $signIns  The session the browser is signed in to.
     * @param  ClockInterface  $clock  The time of the press.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private SignInLinks $links,
        private SignIns $signIns,
        private ClockInterface $clock,
    ) {
        parent::__construct($views, $redirect);
    }

    /**
     * The page, while the link the browser opened still works and the browser is signed in to the
     * session that asked.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    public function show(Request $request): Response|RedirectResponse
    {
        $link = $this->ownLink($request->session());
        if ($link === null || $link->security_change === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }

        return $this->page('signIn.securityLink', ['change' => $link->security_change->words()]);
    }

    /**
     * Prove for the change.
     *
     * @param  PressRequest  $form  The press.
     */
    public function press(PressRequest $form): RedirectResponse
    {
        $session = $form->session();
        $link = $this->ownLink($session);
        $browser = $this->signIns->current();
        if ($link === null || $link->security_change === null || $browser === null) {
            $again = $this->links->recentPress($session, LinkKind::SecurityProof);

            return $this->onTo($again?->security_change === null ? SignInPagesAddresses::LINK_NOT_WORKING : self::changePage($again->security_change));
        }
        if (! $this->links->claim($link, $session)) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }
        SecurityLinkMark::keep($session, $browser, $link->security_change, CarbonImmutable::instance($this->clock->now())->utc());
        OpenedLink::forget($session);

        return $this->onTo(self::changePage($link->security_change));
    }

    /**
     * The link the browser opened, when it is a security proof's link asked in the session this browser
     * is signed in to; null otherwise.
     *
     * @param  Session  $session  The browser's session.
     */
    private function ownLink(Session $session): ?SignInLink
    {
        $link = $this->links->openedIn($session, LinkKind::SecurityProof);
        $browser = $this->signIns->current();

        return $link !== null && $browser !== null && $link->sign_in_session_id === $browser->id && $link->person_id === $browser->personKey() ? $link : null;
    }

    /**
     * The page where a change is made.
     *
     * @param  SecurityChange  $change  The change.
     */
    private static function changePage(SecurityChange $change): string
    {
        return $change === SecurityChange::SecondFactor ? SecondFactorPagesAddresses::FACTORS : SignInPagesAddresses::SECURITY;
    }
}
