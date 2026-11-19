<?php

declare(strict_types=1);

namespace App\Support\CalendarFeeds;

/**
 * The addresses of the calendar feeds (docs/design.md EVT-14, API-23): the server's own address, then the
 * path of the operation that reads the feed. A person's private feed carries its secret in the query and
 * never in the path (LOG-3); the public feed carries no query.
 */
final readonly class CalendarFeedAddresses
{
    /**
     * @param  string  $serverAddress  The server's own address, as the environment gives it.
     */
    public function __construct(private string $serverAddress) {}

    /**
     * The address of the public feed, which any calendar program subscribes to: every published event, or
     * one category's with `categoryId` added to its query.
     */
    public function publicFeed(): string
    {
        return rtrim($this->serverAddress, '/').'/api/v1/calendarFeed';
    }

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
