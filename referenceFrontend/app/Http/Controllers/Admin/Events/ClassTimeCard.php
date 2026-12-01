<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\Relationship;
use App\ApiClient\TimeEntry;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * What the Class time card of a class's attendance page draws (docs/design.md INS-1, INS-2): each
 * instructor at each meeting, as `listEventTimeEntries` answers them and in its order, with the meeting's
 * day, the times it was scheduled for, and when the instructor really started and stopped it, or that a
 * time was not recorded; a row that was corrected is marked so. The card is drawn only for an admin who
 * may call `listEventTimeEntries`, and only where the list gives entries, which it does only for a timed
 * class; the page draws each row's Edit disabled for one who may not call `correctTimeEntry`; the server
 * judges both again. Every page of the list is read, up to {@see MOST_PAGES}.
 */
final readonly class ClassTimeCard
{
    /** The entries read on one page: the API's largest page. */
    private const int PAGE = 200;

    /** The most pages read. */
    private const int MOST_PAGES = 10;

    /** How a meeting's day is shown. */
    public const string DAY = 'D j M';

    /** How a time of the meeting's day is shown. */
    public const string TIME = 'g:i a';

    /** What a time not recorded reads. */
    public const string NOT_RECORDED = 'Not recorded';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the admin may do.
     * @param  OrganizationTime  $organization  The zone every time is shown in.
     * @param  RefusalsForPeople  $refusals  Makes a refusal of the list fit to show.
     * @param  UrlGenerator  $urls  Each row's form.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private OrganizationTime $organization,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
    ) {}

    /**
     * The card's facts; null where the admin may not read the times or the list gives no entry, so no
     * card is drawn.
     *
     * @param  string  $eventId  The class.
     * @param  list<Relationship>  $relationships  What the admin is to the class, as its read names them: its instructor reads its times.
     * @return ?array{rows: list<array{day: string, instructor: string, scheduled: string, started: string, ended: string, corrected: bool, edit: string}>, refused: ?ShownRefusal}
     */
    public function of(string $eventId, array $relationships = []): ?array
    {
        if (! $this->access->mayCallAs('listEventTimeEntries', $relationships)) {
            return null;
        }
        $entries = $this->entries($eventId, null);
        if ($entries instanceof Refusal) {
            return ['rows' => [], 'refused' => $this->refusals->forPerson($entries, 'listEventTimeEntries')];
        }
        if ($entries === []) {
            return null;
        }
        $zone = $this->organization->zone();

        return ['rows' => array_map(fn (TimeEntry $entry): array => [
            ...self::shown($entry, $zone),
            'corrected' => $entry->correction !== null,
            'edit' => $this->urls->route('admin.events.attendance.timeEntry', ['eventId' => $eventId, 'meetingId' => $entry->meetingId, 'personId' => $entry->instructor->id]),
        ], $entries), 'refused' => null];
    }

    /**
     * The entries of the class, or of one of its meetings, every page of them.
     *
     * @param  string  $eventId  The class.
     * @param  ?string  $meetingId  The meeting; null for every meeting.
     * @return list<TimeEntry>|Refusal
     */
    public function entries(string $eventId, ?string $meetingId): array|Refusal
    {
        $entries = [];
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $list = $this->pool->listEventTimeEntries($eventId, $meetingId, $cursor, self::PAGE)->answer();
            if ($list instanceof Refusal) {
                return $list;
            }
            $entries = [...$entries, ...$list->items];
            $cursor = $list->nextCursor;
            if ($cursor === null) {
                break;
            }
        }

        return $entries;
    }

    /**
     * One entry's words: the meeting's day, the instructor, the scheduled times, and each time recorded,
     * with its day where it falls on another than the meeting's.
     *
     * @param  TimeEntry  $entry  The entry.
     * @param  \DateTimeZone  $zone  The organization's zone.
     * @return array{day: string, instructor: string, scheduled: string, started: string, ended: string}
     */
    public static function shown(TimeEntry $entry, \DateTimeZone $zone): array
    {
        $starts = $entry->scheduledStartsAt->setTimezone($zone);

        return [
            'day' => $starts->format(self::DAY),
            'instructor' => $entry->instructor->name,
            'scheduled' => $starts->format(self::TIME).' to '.$entry->scheduledEndsAt->setTimezone($zone)->format(self::TIME),
            'started' => self::time($entry->startedAt, $starts, $zone),
            'ended' => self::time($entry->stoppedAt, $starts, $zone),
        ];
    }

    /**
     * A time recorded, or that none was.
     *
     * @param  ?\DateTimeImmutable  $moment  The time; null for not recorded.
     * @param  \DateTimeImmutable  $day  The meeting's scheduled start, in the zone.
     * @param  \DateTimeZone  $zone  The organization's zone.
     */
    private static function time(?\DateTimeImmutable $moment, \DateTimeImmutable $day, \DateTimeZone $zone): string
    {
        if ($moment === null) {
            return self::NOT_RECORDED;
        }
        $local = $moment->setTimezone($zone);

        return $local->format('Y-m-d') === $day->format('Y-m-d') ? $local->format(self::TIME) : $local->format(self::DAY.', '.self::TIME);
    }
}
