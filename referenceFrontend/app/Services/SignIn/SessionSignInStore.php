<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\SignInStore;
use App\Http\Controllers\Public\Sessions\HeldPurchases;
use App\Http\Controllers\Public\Sessions\PanelChoices;
use App\Services\Checkout\CheckoutSessions;
use App\Services\DevBar\DevBarChoice;
use App\Services\Purchases\PurchaseSessions;
use App\Services\Theme\ThemeChoice;
use App\Support\SignIn\TokenGrant;
use Illuminate\Contracts\Session\Session;
use Illuminate\Log\Context\Repository;

/**
 * The sign-in kept in Laravel's session store: the frontend's own, encrypted, on its own server
 * (docs/design.md SEC-19). Signing in and signing out each give the browser a new session id and a new
 * forgery secret, so a cookie or a secret seen before either is worth nothing after it.
 *
 * That a request has served a signed-in person, and that it has asked for a renewal, are noted in
 * Laravel's context, hidden from the log, which lasts as long as the request and is never stored: the
 * sign-in can end during the request, and the session forgets it then.
 *
 * The session is written when the request ends, but for a renewal: its new value is written at once
 * ({@see writeNow()}), since the old one is spent at the server the moment it answers. A sign-in is
 * written at once too, since it destroys the entry under the old id the moment it gives the new one. A renewal that went
 * unanswered is written at once too, so the rest it gives the token address holds for every request of
 * the browser whatever ends this one.
 */
final readonly class SessionSignInStore implements SignInStore
{
    /** The session key of the path to go to once a sign-in is finished. */
    public const string RETURN_TO = 'signIn.returnTo';

    /** The session key of the path to go on to once a second factor is set up. */
    public const string AFTER_SET_UP = 'signIn.afterSetUp';

    /** The session key of the signed-in person's token. */
    public const string GRANT = 'signIn.grant';

    /** Laravel's session key of the keys flashed for the next request. */
    private const string FLASHED_NOW = '_flash.new';

    /** Laravel's session key of the keys flashed for this request. */
    private const string FLASHED_BEFORE = '_flash.old';

    /**
     * The session keys of what this browser kept for whoever started it: the seats held at sessions, the
     * joinings, the checkouts, and the discount codes and donations chosen on sessions' panels. A sign-in
     * forgets them all.
     *
     * @var list<string>
     */
    private const array KEPT_BY_WHOEVER_STARTED = [HeldPurchases::SESSION, PurchaseSessions::SESSION, CheckoutSessions::SESSION, PanelChoices::SESSION];

    /** Laravel's session key of what a form sent, kept for the page drawn after it. */
    private const string OLD_INPUT = '_old_input';

    /** The hidden context key that notes a request has served a signed-in person. */
    public const string SERVED = 'signIn.served';

    /** The hidden context key that notes a request has asked for a renewal. */
    public const string RENEWAL_TRIED = 'signIn.renewalTried';

    /** The session key of the moment a renewal was last asked for and not answered. */
    public const string RENEWAL_UNANSWERED = 'signIn.renewalUnansweredAt';

    /** The session key of the digest of the handle the server last answered as not signed in. */
    public const string HANDLE_NOT_SIGNED_IN = 'signIn.handleNotSignedIn';

    /**
     * @param  Session  $session  The browser's session.
     * @param  Repository  $context  Laravel's context, for the request.
     */
    public function __construct(
        private Session $session,
        private Repository $context,
    ) {}

    /**
     * Keep the path to go to once signed in.
     *
     * @param  string  $path  A path on the frontend.
     */
    #[\Override]
    public function keepReturnTo(string $path): void
    {
        $this->session->put(self::RETURN_TO, $path);
    }

    /**
     * Take the path to go to once signed in.
     */
    #[\Override]
    public function takeReturnTo(): ?string
    {
        $path = $this->session->pull(self::RETURN_TO);

        return is_string($path) ? $path : null;
    }

    /**
     * Keep the path to go on to once a second factor is set up.
     *
     * @param  string  $path  A path on the frontend.
     */
    #[\Override]
    public function keepAfterSetUp(string $path): void
    {
        $this->session->put(self::AFTER_SET_UP, $path);
    }

    /**
     * Note that the server answered a handle as not signed in.
     *
     * @param  string  $handleDigest  The handle's digest.
     */
    #[\Override]
    public function noteHandleNotSignedIn(string $handleDigest): void
    {
        $this->session->put(self::HANDLE_NOT_SIGNED_IN, $handleDigest);
    }

    /**
     * The digest of the handle the server last answered as not signed in.
     */
    #[\Override]
    public function handleNotSignedIn(): ?string
    {
        $digest = $this->session->get(self::HANDLE_NOT_SIGNED_IN);

        return is_string($digest) ? $digest : null;
    }

    /**
     * Keep the person's token under a new session id and a new forgery secret. What was typed, what a
     * page left for the next one, and the purchases, checkouts and panel choices this browser kept are forgotten, so
     * nothing of whoever used the browser before passes to the person signing in (SEC-19): a seat a
     * visitor held is never paid by the member who signs in after them; a form kept for a reauthentication names its own person and is offered to
     * nobody else (App\Services\Admin\Reauthentications). The notes that the theme and the development bar
     * kept for the person were read are forgotten too, so the person's own are read on the first page they
     * are shown (App\Services\Theme\ThemeChoice, App\Services\DevBar\DevBarChoice).
     *
     * @param  TokenGrant  $grant  The token and its renewal value.
     */
    #[\Override]
    public function signIn(TokenGrant $grant): void
    {
        $this->session->migrate(true);
        $this->session->regenerateToken();
        foreach ([self::FLASHED_NOW, self::FLASHED_BEFORE] as $list) {
            $keys = $this->session->get($list);
            foreach (is_array($keys) ? $keys : [] as $key) {
                if (is_string($key)) {
                    $this->session->forget($key);
                }
            }
            $this->session->put($list, []);
        }
        $this->session->forget([self::OLD_INPUT, self::RENEWAL_UNANSWERED, self::HANDLE_NOT_SIGNED_IN, ThemeChoice::CHECKED, DevBarChoice::CHECKED, ...self::KEPT_BY_WHOEVER_STARTED]);
        $this->session->put(self::GRANT, $grant->toArray());
        $this->context->addHidden(self::SERVED, true);
        self::writeNow($this->session);
    }

    /**
     * Replace the token after a renewal.
     *
     * @param  TokenGrant  $grant  The new token and renewal value.
     */
    #[\Override]
    public function renew(TokenGrant $grant): void
    {
        $this->session->put(self::GRANT, $grant->toArray());
        $this->session->forget(self::RENEWAL_UNANSWERED);
        $this->context->addHidden(self::SERVED, true);
        self::writeNow($this->session);
    }

    /**
     * Note that a renewal was asked for and not answered.
     *
     * @param  int  $at  The moment it was asked, in seconds since the Unix epoch.
     */
    #[\Override]
    public function noteRenewalUnanswered(int $at): void
    {
        $this->session->put(self::RENEWAL_UNANSWERED, $at);
        self::writeNow($this->session);
    }

    /**
     * When a renewal was last asked for and not answered.
     */
    #[\Override]
    public function renewalUnansweredAt(): ?int
    {
        $at = $this->session->get(self::RENEWAL_UNANSWERED);

        return is_int($at) ? $at : null;
    }

    /**
     * Whether this request has asked for a renewal.
     */
    #[\Override]
    public function renewalTriedThisRequest(): bool
    {
        return $this->context->hasHidden(self::RENEWAL_TRIED);
    }

    /**
     * Note that this request has asked for a renewal.
     */
    #[\Override]
    public function noteRenewalTried(): void
    {
        $this->context->addHidden(self::RENEWAL_TRIED, true);
    }

    /**
     * Write a session to its store now, before its request ends, as the end of the request would write
     * it at this moment, and leave the request's own view of it unchanged: what was flashed for the page
     * this request draws is still there for it, and the end of the request ages it once, as always. So a
     * request that dies after a step it cannot undo (a renewal, a kept form sent again) leaves the session
     * as though it had ended there.
     *
     * @param  Session  $session  The browser's session.
     */
    public static function writeNow(Session $session): void
    {
        $attributes = $session->all();
        $session->save();
        $session->flush();
        $session->put($attributes);
    }

    /**
     * The signed-in person's token.
     */
    #[\Override]
    public function grant(): ?TokenGrant
    {
        $stored = $this->session->get(self::GRANT);
        $grant = is_array($stored) ? TokenGrant::fromStored($stored) : null;
        if ($grant !== null) {
            $this->context->addHidden(self::SERVED, true);
        }

        return $grant;
    }

    /**
     * Forget everything kept for this browser, under a new session id and a new forgery secret.
     */
    #[\Override]
    public function signOut(): void
    {
        $this->session->invalidate();
        $this->session->regenerateToken();
    }

    /**
     * Whether a token is held now, or was earlier in this request.
     */
    #[\Override]
    public function servedSignedIn(): bool
    {
        return $this->grant() !== null || $this->context->hasHidden(self::SERVED);
    }
}
