<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\NoShows;

use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * What the portal's Appeal shares (docs/design.md EVT-22): the form's name, as its refusal names it, the
 * longest reason the server takes, what is said once it is sent, and the page it comes back to. It is
 * opened from the home's To finish (`from=home`) or from the person's registrations (anything else), and
 * only that one word is taken, never an address, so the form leads nowhere else.
 */
final readonly class NoShowAppealForm
{
    /** The form's name, as its refusal names it. */
    public const string FORM = 'noShowAppeal';

    /** The field, in the page's address and in its form, that names the page it comes back to. */
    public const string FROM = 'from';

    /** The value of {@see FROM} for the member's home. */
    public const string FROM_HOME = 'home';

    /** The longest reason the server takes (appealNoShow). */
    public const int REASON_MAX = 1000;

    /** What is said once the appeal is sent. */
    public const string DONE = 'Your appeal was sent. You\'ll be told when it is decided.';

    /** The modal's title. */
    public const string TITLE = 'Appeal';

    /**
     * Whether a request to the page or its form comes from the home.
     *
     * @param  Request  $request  The page's request, or its form's.
     */
    public static function fromHome(Request $request): bool
    {
        return $request->input(self::FROM, $request->query(self::FROM)) === self::FROM_HOME;
    }

    /**
     * The page the form comes back to: the home, or the person's registrations.
     *
     * @param  Request  $request  The page's request, or its form's.
     * @param  UrlGenerator  $urls  The routes.
     */
    public static function backTo(Request $request, UrlGenerator $urls): string
    {
        return $urls->route(self::fromHome($request) ? 'portal.home' : 'portal.registrations');
    }

    /**
     * What the page's address and its form carry, so the way back is kept.
     *
     * @param  bool  $home  Whether it comes back to the home.
     * @return array<string, string>
     */
    public static function carried(bool $home): array
    {
        return $home ? [self::FROM => self::FROM_HOME] : [];
    }
}
