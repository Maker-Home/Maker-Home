<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\CalendarFeeds;

use App\Http\Requests\CalendarFeeds\ReadPersonCalendarFeedRequest;
use App\Http\Resources\CalendarFeeds\CalendarFile;
use App\Models\People\Person;
use App\Services\CalendarFeeds\CalendarFeedCallers;
use App\Services\CalendarFeeds\CalendarFeedFiles;
use App\Support\Refusal;

/**
 * Read a person's private calendar feed (docs/design.md EVT-14, API-23): the sessions they are registered
 * for or teach, as an iCalendar file that their calendar program subscribes to and fetches again every hour, at the
 * secret address the person made.
 *
 * It holds every session that starts from 30 days back to 366 days ahead that the person holds a
 * registration for that is not canceled, or is named on as an instructor, each once, sessions for members
 * included, at most 1000 sessions: one entry a session, with its title, its times in UTC and its status, and nothing else, so no place and no link. A
 * draft and a private session are in no feed.
 *
 * Anyone may read it with the secret of the address, in the query: the person's id alone is answered as a
 * person who does not exist, and so is a secret that is wrong or was replaced, which is written as a
 * refused credential against the caller's address; the rate limit step counts the refusal once, as a
 * failure of the class, and holds a caller past the class's failure number before its secret is looked at.
 */
final readonly class ReadPersonCalendarFeed
{
    /**
     * @param  CalendarFeedFiles  $files  Writes the feed.
     * @param  CalendarFeedCallers  $callers  The check of the secret.
     */
    public function __construct(
        private CalendarFeedFiles $files,
        private CalendarFeedCallers $callers,
    ) {}

    /**
     * The feed.
     *
     * @param  ReadPersonCalendarFeedRequest  $request  The secret.
     * @param  Person  $personId  The person the path named, whose feed it is.
     * @return CalendarFile|Refusal A refusal with code `notFound` for a wrong secret.
     */
    public function __invoke(ReadPersonCalendarFeedRequest $request, Person $personId): CalendarFile|Refusal
    {
        $proven = $this->callers->proven($request, $personId, $request->secret());

        return $proven instanceof Refusal ? $proven : $this->files->personFeed($personId);
    }
}
