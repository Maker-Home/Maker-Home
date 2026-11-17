<?php

declare(strict_types=1);

namespace App\Support\CalendarFeeds;

/**
 * The address of a person's private calendar feed (docs/design.md EVT-14, API-23): the server's own
 * address, then the path of the operation that reads the feed, with the secret in its query and never its
 * path (LOG-3).
 */
final readonly class CalendarFeedAddresses
{
    /**
     * @param  string  $serverAddress  The server's own address, as the environment gives it.
     */
    public function __construct(private string $serverAddress) {}

    /**
     * The address of a person's feed.
     *
     * @param  string  $personId  The person's public id.
     * @param  CalendarFeedSecret  $secret  The feed's secret.
     */
    public function of(string $personId, CalendarFeedSecret $secret): string
    {
        return rtrim($this->serverAddress, '/').'/api/v1/people/'.rawurlencode($personId).'/calendarFeed?secret='.rawurlencode($secret->text());
    }
}
