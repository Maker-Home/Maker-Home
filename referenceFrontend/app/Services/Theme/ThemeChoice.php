<?php

declare(strict_types=1);

namespace App\Services\Theme;

use App\Enums\Theme;
use App\Services\AppData\FrontendAppData;
use App\Services\SignIn\SignedInSession;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Contracts\Cookie\QueueingFactory;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The site's theme a person chose (docs/design.md section 5.4, API-27), read and written in one place.
 *
 * It is kept twice. In this browser, in the cookie `__Host-mhTheme`, which holds one of the three words
 * and nothing else, set as the frontend's other cookies are (HttpOnly, Secure, SameSite=Lax, for the
 * exact host with no Domain and the path `/`, kept a year, and encrypted with the frontend's key by the
 * web group's cookie step): so the server draws each page in the theme at once, a visitor's choice is
 * kept, and so is the choice on a page drawn before the person is known. And for a signed-in person, in
 * the frontend's app data for them ({@see FrontendAppData}), under the key `theme` beside the tours taken,
 * written by a merge that names that key alone: so the choice follows the person wherever they sign in.
 *
 * Every page reads the cookie and asks the API nothing for it. The app data is read once a sign-in: the
 * first page drawn after a person signs in reads it (the one read of the app data a request makes, which
 * a guided tour on that page shares), and the session then notes it was read, so no later page reads it
 * for the theme. The kept choice there wins over the cookie and is written to the cookie. A sign-in
 * forgets the note (App\Services\SignIn\SessionSignInStore), so each person's choice is read at their own
 * sign-in. A read that could not be made notes nothing and is tried on the next page. A value that is not
 * one of the three words, in the cookie or the app data, is no choice; nobody's choice is dark. The choice
 * is a signed-in person's: a page drawn for nobody signed in, the public pages and the sign-in's, is light,
 * whatever the cookie says, and offers no control; the cookie waits for the next sign-in.
 * One instance serves one request.
 */
#[Scoped]
final class ThemeChoice
{
    /** The cookie that keeps the choice in this browser. */
    public const string COOKIE = '__Host-mhTheme';

    /** How long the cookie is kept: a year. */
    public const int COOKIE_SECONDS = 31_536_000;

    /** The key of the app data that keeps the person's choice. */
    public const string KEY = 'theme';

    /** The session key that notes the person's kept choice was read at this sign-in. */
    public const string CHECKED = 'theme.checked';

    /** Whether the choice has been settled in this request. */
    private bool $settled = false;

    /** The choice as settled; null where there is none. */
    private ?Theme $chosen = null;

    /**
     * @param  FrontendAppData  $appData  The frontend's app data for the person.
     * @param  SignedInSession  $signedIn  Whether someone is signed in.
     * @param  Request  $request  The request, for its cookie and its session.
     * @param  QueueingFactory  $cookies  Where a cookie is queued for the answer.
     * @param  ClockInterface  $clock  The time, for when the cookie runs out.
     */
    public function __construct(
        private readonly FrontendAppData $appData,
        private readonly SignedInSession $signedIn,
        private readonly Request $request,
        private readonly QueueingFactory $cookies,
        private readonly ClockInterface $clock,
    ) {}

    /**
     * The signed-in person's choice: the cookie's, or, on the first page after a sign-in, the person's
     * kept one where they have one, which is then written to the cookie.
     *
     * @return ?Theme Null where there is none, and for nobody signed in.
     */
    public function chosen(): ?Theme
    {
        if ($this->settled) {
            return $this->chosen;
        }
        $this->settled = true;
        if (! $this->request->hasSession() || ! $this->signedIn->isSignedIn()) {
            return null;
        }
        $cookie = $this->request->cookies->get(self::COOKIE);
        $this->chosen = Theme::fromKept(is_string($cookie) ? $cookie : null);
        $session = $this->request->session();
        if ($session->has(self::CHECKED)) {
            return $this->chosen;
        }
        $data = $this->appData->data();
        if ($data === null) {
            return $this->chosen;
        }
        $session->put(self::CHECKED, true);
        $value = $data->{self::KEY} ?? null;
        $kept = Theme::fromKept(is_string($value) ? $value : null);
        if ($kept !== null && $kept !== $this->chosen) {
            $this->chosen = $kept;
            $this->queueCookie($kept);
        }

        return $this->chosen;
    }

    /**
     * The theme the page is shown in: the signed-in person's choice, dark where they have none, and light
     * for nobody signed in.
     */
    public function shown(): Theme
    {
        if (! $this->request->hasSession() || ! $this->signedIn->isSignedIn()) {
            return Theme::Light;
        }

        return $this->chosen() ?? Theme::START;
    }

    /**
     * Keep the signed-in person's choice: in this browser's cookie, and in the app data, naming that key
     * alone.
     *
     * @param  Theme  $theme  The theme chosen.
     * @return bool Whether it was kept wherever it is kept: false where the server did not keep it for
     *              the person, the cookie still being written.
     */
    public function choose(Theme $theme): bool
    {
        $this->settled = true;
        $this->chosen = $theme;
        $this->queueCookie($theme);
        $patch = new \stdClass;
        $patch->{self::KEY} = $theme->value;
        $kept = $this->appData->change($patch);
        if ($kept && $this->request->hasSession()) {
            $this->request->session()->put(self::CHECKED, true);
        }

        return $kept;
    }

    /**
     * Queue the cookie that keeps the choice in this browser.
     *
     * @param  Theme  $theme  The theme.
     */
    private function queueCookie(Theme $theme): void
    {
        $this->cookies->queue(Cookie::create(self::COOKIE, $theme->value, $this->clock->now()->getTimestamp() + self::COOKIE_SECONDS, '/', null, true, true, false, Cookie::SAMESITE_LAX));
    }
}
