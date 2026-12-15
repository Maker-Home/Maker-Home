<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\Sessions\AreaRepository;
use App\Enums\Sessions\SessionPlaceType;
use App\Http\Resources\Calendar\AreaBusyTime;
use App\Http\Resources\Reference;
use App\Support\Api\CursorPager;
use App\Support\Api\Page as ListPage;
use App\Support\Api\PageRequest;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The times areas are taken by private sessions (docs/design.md EVT-25, EVT-26): for each area a private
 * session held in areas books, while the session is not canceled, the area and the span it is held for, its
 * part or else the session, and nothing else of the session. A session is in a span where it starts on one of
 * its days, a day where the organization is, as the calendar reckons days
 * ({@see SessionDays}). The area is answered retired or not, since a retired area stays on the sessions that
 * name it. A published session, a draft, a canceled private session, and a private session online, elsewhere or
 * with no place give none.
 *
 * Each area a session books is one item, in the order of its span's start and then of its row key, and
 * nothing groups the items of one session or names it, so a caller learns of a private session only that an
 * area is taken for a time. Every caller is answered the same. A page reads its rows in one statement and
 * its areas in one more.
 */
final readonly class AreaBusyTimes
{
    /** How a moment is written into a query, with its microseconds and its offset. */
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionResolverInterface  $connections  The records. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the list.
     * @param  SessionDays  $days  The organization's days.
     * @param  AreaRepository  $areas  The areas a page names.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private SessionDays $days,
        private AreaRepository $areas,
    ) {}

    /**
     * One page of the busy times whose sessions start on a day of a span.
     *
     * @param  string  $from  The span's first day, `Y-m-d`, where the organization is.
     * @param  string  $until  Its last day, `Y-m-d`, on or after the first.
     * @param  PageRequest  $request  The page of the list asked for.
     * @return ListPage<AreaBusyTime>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     *
     * @throws \LogicException When an area the list joined is not given by the areas, which nothing leaves so.
     */
    public function page(string $from, string $until, PageRequest $request): ListPage|Refusal
    {
        $start = $this->days->startOf($from)->format(self::MOMENT);
        $end = $this->days->startOf(SessionDays::daysAfter($until, 1))->format(self::MOMENT);
        $connection = $this->connections->connection();
        $inner = $connection->table('session_areas')
            ->join('sessions', 'sessions.id', '=', 'session_areas.session_id')
            ->where('sessions.private', true)
            ->whereNull('sessions.canceled_at')
            ->where('sessions.place_type', SessionPlaceType::Area->value)
            ->where('sessions.starts_at', '>=', $start)
            ->where('sessions.starts_at', '<', $end)
            ->selectRaw('session_areas.id AS row_key, COALESCE(session_areas.starts_at, sessions.starts_at) AS starts_at, COALESCE(session_areas.ends_at, sessions.ends_at) AS ends_at, session_areas.area_id AS area_key');
        $ordered = $inner->newQuery()->fromSub($inner, 'busy')->orderBy('starts_at')->orderBy('row_key');
        $page = $this->pager->page($ordered, $request);
        if ($page instanceof Refusal) {
            return $page;
        }
        $rows = [];
        foreach ($page->items as $row) {
            /** @var object{row_key: int, starts_at: string, ends_at: string, area_key: int} $row */
            $rows[] = $row;
        }
        $areas = $this->areas->getByKeys(array_values(array_unique(array_map(static fn (object $row): int => (int) $row->area_key, $rows))));
        $items = [];
        foreach ($rows as $row) {
            $area = $areas[(int) $row->area_key] ?? throw new \LogicException('A busy time is listed only for an area on record.');
            $id = PublicId::fromText($area->id);
            if (! $id instanceof PublicId) {
                throw new \LogicException('An area keeps a public id.');
            }
            $startsAt = new \DateTimeImmutable($row->starts_at);
            $items[] = new AreaBusyTime(Reference::byId($id, $area->name), $startsAt, new \DateTimeImmutable($row->ends_at), $this->days->dayOf($startsAt));
        }

        return $page->withItems($items);
    }
}
