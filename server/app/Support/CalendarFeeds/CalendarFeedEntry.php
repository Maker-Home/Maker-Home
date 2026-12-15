<?php

declare(strict_types=1);

namespace App\Support\CalendarFeeds;

/**
 * One session as a calendar feed holds it (docs/design.md EVT-14, API-23): one `VEVENT` of
 * the file. A private feed's entry holds no place and no link.
 */
final readonly class CalendarFeedEntry
{
    /**
     * @param  string  $uid  What names this session in every calendar, the same on each fetch: the session's id.
     * @param  string  $title  What the session is called.
     * @param  \DateTimeInterface  $startsAt  The session's start.
     * @param  \DateTimeInterface  $endsAt  Its end, later than its start.
     * @param  bool  $canceled  Whether the session is canceled.
     * @param  \DateTimeInterface  $revisedAt  When what the feed says of the session last changed.
     * @param  ?string  $location  Where it is, in words; null for none given.
     * @param  ?string  $url  The address of the session's page; null for none given.
     */
    public function __construct(
        public string $uid,
        public string $title,
        public \DateTimeInterface $startsAt,
        public \DateTimeInterface $endsAt,
        public bool $canceled,
        public \DateTimeInterface $revisedAt,
        public ?string $location = null,
        public ?string $url = null,
    ) {}
}
