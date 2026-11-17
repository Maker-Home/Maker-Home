<?php

declare(strict_types=1);

namespace App\Support\CalendarFeeds;

use App\Models\CalendarFeeds\CalendarFeed;

/**
 * A person's feed just made, with its secret, which exists only until the address is shown.
 */
final readonly class MadeCalendarFeed
{
    /**
     * @param  CalendarFeed  $feed  The record, which keeps the secret's fingerprint alone.
     * @param  CalendarFeedSecret  $secret  The secret.
     */
    public function __construct(
        public CalendarFeed $feed,
        public CalendarFeedSecret $secret,
    ) {}
}
