<?php

declare(strict_types=1);

namespace App\Support\CalendarFeeds;

/**
 * One meeting of an event as a calendar feed holds it (docs/design.md EVT-14, API-23): one `VEVENT` of
 * the file. A private feed's entry holds no place and no link.
 */
final readonly class CalendarFeedEntry
{
    /**
     * @param  string  $uid  What names this meeting in every calendar, the same on each fetch: the event's id and the meeting's number.
     * @param  string  $title  What the event is called.
     * @param  \DateTimeInterface  $startsAt  The meeting's start.
     * @param  \DateTimeInterface  $endsAt  Its end, later than its start.
     * @param  bool  $canceled  Whether the event is canceled.
     * @param  \DateTimeInterface  $revisedAt  When what the feed says of the event last changed.
     * @param  ?string  $location  Where it is, in words; null for none given.
     * @param  ?string  $url  The address of the event's page; null for none given.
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
