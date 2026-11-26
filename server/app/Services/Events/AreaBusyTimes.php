<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\EventGround\AreaBook;
use App\Enums\Events\EventPlaceType;
use App\Http\Resources\Areas\AreaSummary;
use App\Http\Resources\Calendar\AreaBusyTime;
use App\Support\Api\CursorPager;
use App\Support\Api\Page as ListPage;
use App\Support\Api\PageRequest;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The times areas are taken by private events (docs/design.md EVT-25, EVT-26): for each meeting of a
 * private event held in an area, while the event is not canceled, the area and the meeting's start and
 * end, and nothing else of the event. A meeting is in a span where it starts on one of its days, a day
 * where the organization is, as the calendar reckons days ({@see EventDays}). The area is answered
 * retired or not, since a retired area stays on the events that name it. A published event, a draft,
 * a canceled private event, and a private event online, elsewhere or with no place give none.
 *
 * Each meeting is one item, in the order of its start and then of its row key, and nothing groups the
 * items of one event or names it, so a caller learns of a private event only that an area is taken for a
 * time. Every caller is answered the same. A page reads its meetings in one statement and its areas in
 * one more.
 */
final readonly class AreaBusyTimes
{
    /** How a moment is written into a query, with its microseconds and its offset. */
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionResolverInterface  $connections  The records. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the list.
     * @param  EventDays  $days  The organization's days.
     * @param  AreaBook  $areas  The areas a page names.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private EventDays $days,
        private AreaBook $areas,
    ) {}

    /**
     * One page of the busy times whose meetings start on a day of a span.
     *
     * @param  string  $from  The span's first day, `Y-m-d`, where the organization is.
     * @param  string  $until  Its last day, `Y-m-d`, on or after the first.
     * @param  PageRequest  $request  The page of the list asked for.
     * @return ListPage<AreaBusyTime>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     *
     * @throws \LogicException When an area the list joined is not given by the areas, which nothing leaves so.
     */
    public function page(string $from, string $until, PageRequest $request): ListPage|Refusal
    {
        $start = $this->days->startOf($from)->format(self::MOMENT);
        $end = $this->days->startOf(EventDays::daysAfter($until, 1))->format(self::MOMENT);
        $connection = $this->connections->connection();
        $inner = $connection->table('event_meetings')
            ->join('events', 'events.id', '=', 'event_meetings.event_id')
            ->where('events.private', true)
            ->whereNull('events.canceled_at')
            ->where('events.place_type', EventPlaceType::Area->value)
            ->join('areas', 'areas.id', '=', 'events.area_id')
            ->where('event_meetings.starts_at', '>=', $start)
            ->where('event_meetings.starts_at', '<', $end)
            ->select(['event_meetings.id as meeting_key', 'event_meetings.starts_at', 'event_meetings.ends_at', 'events.area_id as area_key']);
        $ordered = $inner->newQuery()->fromSub($inner, 'busy')->orderBy('starts_at')->orderBy('meeting_key');
        $page = $this->pager->page($ordered, $request);
        if ($page instanceof Refusal) {
            return $page;
        }
        $rows = [];
        foreach ($page->items as $row) {
            /** @var object{meeting_key: int, starts_at: string, ends_at: string, area_key: int} $row */
            $rows[] = $row;
        }
        $areas = $this->areas->byKeys(array_values(array_unique(array_map(static fn (object $row): int => (int) $row->area_key, $rows))));
        $items = [];
        foreach ($rows as $row) {
            $area = $areas[(int) $row->area_key] ?? throw new \LogicException('A busy time is listed only for an area on record.');
            $id = PublicId::fromText($area->id);
            if (! $id instanceof PublicId) {
                throw new \LogicException('An area keeps a public id.');
            }
            $startsAt = new \DateTimeImmutable($row->starts_at);
            $items[] = new AreaBusyTime(new AreaSummary($id, $area->name), $startsAt, new \DateTimeImmutable($row->ends_at), $this->days->dayOf($startsAt));
        }

        return new ListPage($items, $page->nextCursor);
    }
}
