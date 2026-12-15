<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\CalendarFeeds;

use App\Http\Requests\CalendarFeeds\ReadCalendarFeedRequest;
use App\Http\Resources\CalendarFeeds\CalendarFile;
use App\Services\CalendarFeeds\CalendarFeedFiles;

/**
 * Read the public calendar feed (docs/design.md EVT-14, EVT-2, D216): the published sessions as an iCalendar
 * file that any calendar program subscribes to and fetches again every hour, of every category or of one.
 * A calendar program reads it at the address a page of the frontend gives.
 *
 * It holds every published session that starts from 30 days back to 366 days ahead, at most 1000 sessions,
 * the soonest first, as a visitor's calendar gives them, whoever calls: one entry a session, with its
 * title, its times in UTC, the place, the address of the session's page where a first-party frontend is registered,
 * and its status, cancelled until the session is over. A session for members is given by its title, times
 * and status alone. A draft and a private session are in no feed. Anyone may read it.
 */
final readonly class ReadCalendarFeed
{
    /**
     * @param  CalendarFeedFiles  $files  Writes the feed.
     */
    public function __construct(private CalendarFeedFiles $files) {}

    /**
     * The feed.
     *
     * @param  ReadCalendarFeedRequest  $request  The category asked for.
     */
    public function __invoke(ReadCalendarFeedRequest $request): CalendarFile
    {
        return $this->files->publicFeed($request->categoryId());
    }
}
