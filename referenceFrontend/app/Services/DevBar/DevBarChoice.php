<?php

declare(strict_types=1);

namespace App\Services\DevBar;

use App\Enums\EnvironmentName;
use App\Services\AppData\FrontendAppData;
use App\Services\SignIn\SignedInSession;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Cookie\QueueingFactory;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Whether a person has the development bar drawn at the foot of each page (docs/design.md section 5.4,
 * API-27), a choice of Preferences, read and written in one place, and kept as the theme is
 * (App\Services\Theme\ThemeChoice).
 *
 * It is kept twice. In this browser, in the cookie `__Host-mhDevBar`, which holds `on` or `off` and nothing
 * else, set as the theme's is (HttpOnly, Secure, SameSite=Lax, for the exact host with no Domain and the
 * path `/`, kept a year, and encrypted with the frontend's key by the web group's cookie step). And for a
 * signed-in person, in the frontend's app data for them ({@see FrontendAppData}), under the key `devBar`,
 * written by a merge that names that key alone, so the choice follows the person wherever they sign in.
 *
 * Every page reads the cookie and asks the API nothing for it. The app data comes with the read of who is
 * calling, the one the theme's choice reads on the same page, so one read a sign-in gives both. It is
 * taken on the first page after a sign-in, and the session then notes it was taken, so no later page takes
 * it again. The kept choice there wins over the cookie and is written to the cookie. A sign-in forgets the
 * note (App\Services\SignIn\SessionSignInStore). A read that could not be made notes nothing and is tried
 * on the next page. A value that is not `on` or `off`, in the cookie or the app data, is no choice. With
 * none, the bar is on on a development site and off everywhere else
 * ({@see EnvironmentName::drawsDevelopmentBarFromTheStart()}), and off on any site whose environment sets
 * `MH_DEV_BAR` to `off` ({@see self::OFF_KEY}), as the browser stage does. The choice is a signed-in person's: a page drawn for
 * nobody signed in draws no bar, whatever the cookie says. One instance serves one request.
 */
#[Scoped]
final class DevBarChoice
{
    /** The cookie that keeps the choice in this browser. */
    public const string COOKIE = '__Host-mhDevBar';

    /** How long the cookie is kept: a year. */
    public const int COOKIE_SECONDS = 31_536_000;

    /** The key of the app data that keeps the person's choice. */
    public const string KEY = 'devBar';

    /** The session key that notes the person's kept choice was read at this sign-in. */
    public const string CHECKED = 'devBar.checked';

    /** The word kept for a bar drawn. */
    public const string ON = 'on';

    /** The word kept for a bar not drawn. */
    public const string OFF = 'off';

    /** The configuration key of whether the bar is off from the start, whatever the environment's name. */
    public const string OFF_KEY = 'frontend.dev_bar_off_from_the_start';

    /** Whether the choice has been settled in this request. */
    private bool $settled = false;

    /** The choice as settled; null where there is none. */
    private ?bool $chosen = null;

    /**
     * @param  FrontendAppData  $appData  The frontend's app data for the person.
     * @param  SignedInSession  $signedIn  Whether someone is signed in.
     * @param  EnvironmentName  $environment  Where the frontend runs, for the start.
     * @param  Request  $request  The request, for its cookie and its session.
     * @param  QueueingFactory  $cookies  Where a cookie is queued for the answer.
     * @param  ClockInterface  $clock  The time, for when the cookie runs out.
     * @param  Repository  $config  Whether the bar is off from the start, `frontend.dev_bar_off_from_the_start`.
     */
    public function __construct(
        private readonly FrontendAppData $appData,
        private readonly SignedInSession $signedIn,
        private readonly EnvironmentName $environment,
        private readonly Request $request,
        private readonly QueueingFactory $cookies,
        private readonly ClockInterface $clock,
        private readonly Repository $config,
    ) {}

    /**
     * The choice a kept word names.
     *
     * @param  ?string  $value  What a cookie, a form or the app data holds, null where it holds nothing that is text.
     * @return ?bool Null where it is neither `on` nor `off`, which counts as no choice.
     */
    public static function fromKept(?string $value): ?bool
    {
        return match ($value) {
            self::ON => true,
            self::OFF => false,
            default => null,
        };
    }

    /**
     * The signed-in person's choice: the cookie's, or, on the first page after a sign-in, the person's
     * kept one where they have one, which is then written to the cookie.
     *
     * @return ?bool Null where there is none, and for nobody signed in.
     */
    public function chosen(): ?bool
    {
        if ($this->settled) {
            return $this->chosen;
        }
        $this->settled = true;
        if (! $this->request->hasSession() || ! $this->signedIn->isSignedIn()) {
            return null;
        }
        $cookie = $this->request->cookies->get(self::COOKIE);
        $this->chosen = self::fromKept(is_string($cookie) ? $cookie : null);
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
        $kept = self::fromKept(is_string($value) ? $value : null);
        if ($kept !== null && $kept !== $this->chosen) {
            $this->chosen = $kept;
            $this->queueCookie($kept);
        }

        return $this->chosen;
    }

    /**
     * Whether the choice is offered: to anyone signed in, on any site. A page drawn for them holds the place
     * of the bar, so that the choice made in Preferences draws the bar or takes it away in place.
     */
    public function offered(): bool
    {
        return $this->request->hasSession() && $this->signedIn->isSignedIn();
    }

    /**
     * Whether the bar is drawn: the signed-in person's choice, the start where they have none, and never
     * for nobody signed in. The start is off where the frontend's environment turns it off, and otherwise
     * the environment's.
     */
    public function shown(): bool
    {
        if (! $this->offered()) {
            return false;
        }

        return $this->chosen() ?? ($this->config->get(self::OFF_KEY) !== true && $this->environment->drawsDevelopmentBarFromTheStart());
    }

    /**
     * Keep the signed-in person's choice: in this browser's cookie, and in the app data, naming that key
     * alone.
     *
     * @param  bool  $on  Whether the bar is drawn.
     * @return bool Whether it was kept wherever it is kept: false where the server did not keep it for
     *              the person, the cookie still being written.
     */
    public function choose(bool $on): bool
    {
        $this->settled = true;
        $this->chosen = $on;
        $this->queueCookie($on);
        $patch = new \stdClass;
        $patch->{self::KEY} = $on ? self::ON : self::OFF;
        $kept = $this->appData->change($patch);
        if ($kept && $this->request->hasSession()) {
            $this->request->session()->put(self::CHECKED, true);
        }

        return $kept;
    }

    /**
     * Queue the cookie that keeps the choice in this browser.
     *
     * @param  bool  $on  Whether the bar is drawn.
     */
    private function queueCookie(bool $on): void
    {
        $this->cookies->queue(Cookie::create(self::COOKIE, $on ? self::ON : self::OFF, $this->clock->now()->getTimestamp() + self::COOKIE_SECONDS, '/', null, true, true, false, Cookie::SAMESITE_LAX));
    }
}
