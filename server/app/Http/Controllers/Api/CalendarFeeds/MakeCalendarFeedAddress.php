<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\CalendarFeeds;

use App\Http\Resources\CalendarFeeds\CalendarFeedAddress;
use App\Models\People\Person;
use App\Services\CalendarFeeds\CalendarFeeds;
use App\Support\CalendarFeeds\CalendarFeedAddresses;

/**
 * Make the secret address of one's own calendar feed (docs/design.md EVT-14, API-23, LOG-3), behind a
 * recent reauthentication. The person's calendar page calls it when the person asks for their address.
 *
 * The answer carries the address this once and never again: the server keeps a fingerprint of its secret
 * alone, so a lost address is replaced by a new one. A new address stops the one before at once. No
 * idempotency key is taken, since a kept answer would hold the address, and a second press makes one more
 * address, which stops the first. A person's own alone: nobody makes another's, and no key does.
 */
final readonly class MakeCalendarFeedAddress
{
    /**
     * @param  CalendarFeeds  $feeds  Makes the feed's secret.
     * @param  CalendarFeedAddresses  $addresses  Writes the address.
     */
    public function __construct(
        private CalendarFeeds $feeds,
        private CalendarFeedAddresses $addresses,
    ) {}

    /**
     * Make it.
     *
     * @param  Person  $personId  The person the path named, whose feed it is.
     */
    public function __invoke(Person $personId): CalendarFeedAddress
    {
        $made = $this->feeds->make($personId);

        return new CalendarFeedAddress($this->addresses->of($personId->public_id, $made->secret), $made->feed->created_at);
    }
}
