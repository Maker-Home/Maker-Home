<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\NoShows;

use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * What the portal's Appeal shares (docs/design.md EVT-22): the form's name, as its refusal names it, the
 * longest reason the server takes, what is said once it is sent, and the page it comes back to. It is
 * opened from the home's To finish (`from=home`), from the panel of the missed class (`from=event`, with
 * the event's id) or from the person's registrations (anything else), and only that word and an id are
 * taken, never an address, so the form leads nowhere else.
 */
final readonly class NoShowAppealForm
{
    /** The form's name, as its refusal names it. */
    public const string FORM = 'noShowAppeal';

    /** The field, in the page's address and in its form, that names the page it comes back to. */
    public const string FROM = 'from';

    /** The value of {@see FROM} for the member's home. */
    public const string FROM_HOME = 'home';

    /** The value of {@see FROM} for the panel of the missed class, whose event {@see EVENT} names. */
    public const string FROM_EVENT = 'event';

    /** The field, in the page's address and in its form, that names the event of the panel it comes back to. */
    public const string EVENT = 'eventId';

    /** What an event's id is made of, as the server writes one. */
    private const string ID_PATTERN = '/^[A-Za-z0-9]{22,64}$/';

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
     * The event of the panel a request to the page or its form comes from; null where it comes from
     * elsewhere, or the id is not one.
     *
     * @param  Request  $request  The page's request, or its form's.
     */
    public static function fromEvent(Request $request): ?string
    {
        if ($request->input(self::FROM, $request->query(self::FROM)) !== self::FROM_EVENT) {
            return null;
        }
        $eventId = $request->input(self::EVENT, $request->query(self::EVENT));

        return is_string($eventId) && preg_match(self::ID_PATTERN, $eventId) === 1 ? $eventId : null;
    }

    /**
     * The page the form comes back to: the home, the event's own page, or the person's registrations.
     *
     * @param  Request  $request  The page's request, or its form's.
     * @param  UrlGenerator  $urls  The routes.
     */
    public static function backTo(Request $request, UrlGenerator $urls): string
    {
        $eventId = self::fromEvent($request);
        if ($eventId !== null) {
            return $urls->route('events.event', ['eventId' => $eventId]);
        }

        return $urls->route(self::fromHome($request) ? 'portal.home' : 'portal.registrations');
    }

    /**
     * What the page's address and its form carry, so the way back is kept.
     *
     * @param  Request  $request  The page's request, or its form's.
     * @return array<string, string>
     */
    public static function carried(Request $request): array
    {
        $eventId = self::fromEvent($request);
        if ($eventId !== null) {
            return [self::FROM => self::FROM_EVENT, self::EVENT => $eventId];
        }

        return self::fromHome($request) ? [self::FROM => self::FROM_HOME] : [];
    }
}
