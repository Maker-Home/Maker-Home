<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\NoShows;

use App\Support\Addresses\Addresses;
use App\Support\Ids;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * What the portal's Appeal shares (docs/design.md EVT-22): the form's name, as its refusal names it, the
 * longest reason the server takes, what is said once it is sent, and the page it comes back to. It is
 * opened from the home's To finish (`from=home`), from the panel of the missed class (`from=session`, with
 * the session's id), from a guardian's page of their child's registrations (`from=child`, with the child's
 * id) or from the person's registrations (anything else), and only that word and an id are taken, never
 * an address, so the form leads nowhere else.
 */
final readonly class NoShowAppealForm
{
    /** The form's name, as its refusal names it. */
    public const string FORM = 'noShowAppeal';

    /** The field, in the page's address and in its form, that names the page it comes back to. */
    public const string FROM = 'from';

    /** The value of {@see FROM} for the member's home. */
    public const string FROM_HOME = 'home';

    /** The value of {@see FROM} for the panel of the missed class, whose session {@see EVENT} names. */
    public const string FROM_EVENT = 'session';

    /** The field, in the page's address and in its form, that names the session of the panel it comes back to. */
    public const string EVENT = 'sessionId';

    /** The value of {@see FROM} for a guardian's page of their child's registrations, whose child {@see PERSON} names. */
    public const string FROM_CHILD = 'child';

    /** The field, in the page's address and in its form, that names the child whose registrations it comes back to. */
    public const string PERSON = 'personId';

    /** What an id is made of, as the server writes one. */
    private const string ID_PATTERN = Ids::REGEX;

    /** The longest reason the server takes (appealNoShow). */
    public const int REASON_MAX = 1000;

    /** What is said once the appeal is sent. */
    public const string DONE = 'Appeal sent';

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
     * The session of the panel a request to the page or its form comes from; null where it comes from
     * elsewhere, or the id is not one.
     *
     * @param  Request  $request  The page's request, or its form's.
     */
    public static function fromEvent(Request $request): ?string
    {
        return self::idFrom($request, self::FROM_EVENT, self::EVENT);
    }

    /**
     * The child of the guardian's page of registrations a request to the page or its form comes from; null
     * where it comes from elsewhere, or the id is not one. Whether the person is the guardian's child is
     * that page's to say when it is drawn.
     *
     * @param  Request  $request  The page's request, or its form's.
     */
    public static function fromChild(Request $request): ?string
    {
        return self::idFrom($request, self::FROM_CHILD, self::PERSON);
    }

    /**
     * The id a request to the page or its form carries beside one word of {@see FROM}; null where it
     * carries another word, or the id is not one.
     *
     * @param  Request  $request  The page's request, or its form's.
     * @param  string  $from  The word of {@see FROM}.
     * @param  string  $field  The field that carries the id.
     */
    private static function idFrom(Request $request, string $from, string $field): ?string
    {
        if ($request->input(self::FROM, $request->query(self::FROM)) !== $from) {
            return null;
        }
        $id = $request->input($field, $request->query($field));

        return is_string($id) && preg_match(self::ID_PATTERN, $id) === 1 ? $id : null;
    }

    /**
     * The page the form comes back to: the home, the session's own page, the guardian's page of their
     * child's registrations, or the person's registrations.
     *
     * @param  Request  $request  The page's request, or its form's.
     * @param  UrlGenerator  $urls  The routes.
     * @param  Addresses  $addresses  The session's page, by its id.
     */
    public static function backTo(Request $request, UrlGenerator $urls, Addresses $addresses): string
    {
        $sessionId = self::fromEvent($request);
        if ($sessionId !== null) {
            return $addresses->sessionById($sessionId);
        }
        $childId = self::fromChild($request);
        if ($childId !== null) {
            return $urls->route('portal.profile.child.registrations', ['personId' => $childId]);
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
        $sessionId = self::fromEvent($request);
        if ($sessionId !== null) {
            return [self::FROM => self::FROM_EVENT, self::EVENT => $sessionId];
        }
        $childId = self::fromChild($request);
        if ($childId !== null) {
            return [self::FROM => self::FROM_CHILD, self::PERSON => $childId];
        }

        return self::fromHome($request) ? [self::FROM => self::FROM_HOME] : [];
    }
}
