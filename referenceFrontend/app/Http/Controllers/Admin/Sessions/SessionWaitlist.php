<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\Session;
use App\ApiClient\SessionRegistration;
use App\ApiClient\WaitlistEntry;
use App\Http\Controllers\Public\Sessions\WaitlistWords;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * A session's waiting list, for the admins' page of it (docs/design.md EVT-31, `listSessionWaitlistEntries`):
 * the people waiting or with a seat offered, in the order they joined, as the server lists them. It is
 * drawn only where the session has a waiting list, a limit of seats on a session people register for here,
 * and only for a person who may call `listSessionWaitlistEntries`.
 */
final readonly class SessionWaitlist
{
    /** How many places the card lists. */
    public const int PAGE = 100;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $person  What the admin may do.
     * @param  RefusalsForPeople  $refusals  A refused list as the page shows it.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The places for the page, where the card is drawn.
     *
     * @param  Session  $session  The session, as readSession answered it.
     * @return list<WaitlistEntry>|ShownRefusal|null The places waiting or offered; the refusal of their
     *                                               list; null where the card is not drawn.
     */
    public function of(Session $session): array|ShownRefusal|null
    {
        if ($session->registration !== SessionRegistration::Here || $session->seats?->limit === null || ! $this->person->mayCall('listSessionWaitlistEntries')) {
            return null;
        }
        // The places come with the session, as its include, and are read alone where its read did not give them.
        $list = $session->included->waitlistEntries ?? $this->api->listSessionWaitlistEntries($session->id, null, null, self::PAGE);
        if ($list instanceof Refusal) {
            return $this->refusals->forPerson($list, 'listSessionWaitlistEntries');
        }

        return array_values(array_filter($list->items, static fn (WaitlistEntry $entry): bool => WaitlistWords::standing($entry)));
    }
}
