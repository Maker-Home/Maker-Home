<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\Access\AccessPresence;
use App\Contracts\SettingsReader;
use App\Models\Areas\Area;
use App\Services\Audit\AuditPath;
use App\Support\Access\AccessSettings;
use App\Support\Access\RosterEntry;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Pagination\Cursor;

/**
 * Who is in the building (docs/design.md HW-10, SEC-67, R592, ACC-29, P5, P6): the one function of who is
 * present ({@see AccessPresence}), read at each area at the top that is not retired, over the setting
 * {@see AccessSettings::BUILDING_PRESENCE_SECONDS}. A person who scanned in at more than one area at the
 * top is on the roster once, under the area of their latest allowed check. Nobody is left off it: a
 * person under 18 and a nonmember on a class pass are on it as everyone is. It decides nothing, stores
 * nothing, and writes nothing but the one audit entry of each read. Its statements grow with the areas at
 * the top and never with the people on it.
 *
 * The roster is ordered by display name, then by the person's id, and paged by a cursor of the last
 * person's two, sealed as every cursor is: a person who comes or goes between two pages moves no other.
 */
final readonly class BuildingRoster
{
    /** The cursor's key of the last person's display name. */
    private const string NAME = 'name';

    /** The cursor's key of the last person's id. */
    private const string PERSON = 'personId';

    /**
     * @param  AccessPresence  $presence  Who was present at an area.
     * @param  SettingsReader  $settings  How long a person stays on the roster.
     * @param  CursorPager  $pager  Seals and opens the cursor.
     * @param  AuditPath  $audit  Records each read.
     */
    public function __construct(
        private AccessPresence $presence,
        private SettingsReader $settings,
        private CursorPager $pager,
        private AuditPath $audit,
    ) {}

    /**
     * Everyone in the building at a moment, in the roster's order.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<RosterEntry>
     */
    public function at(\DateTimeImmutable $at): array
    {
        $seconds = $this->settings->integer(AccessSettings::BUILDING_PRESENCE_SECONDS);
        /** @var array<int, RosterEntry> $latest By the person's row key. */
        $latest = [];
        foreach ((new Area)->newQuery()->whereNull('parent_id')->whereNull('retired_at')->orderBy('id')->get()->all() as $area) {
            foreach ($this->presence->presentAt($area, $seconds, $at) as $present) {
                $known = $latest[$present->person->id] ?? null;
                if ($known === null || $present->lastCheckAt > $known->lastCheckAt) {
                    $latest[$present->person->id] = new RosterEntry($present->person, $area, $present->lastCheckAt);
                }
            }
        }
        $entries = array_values($latest);
        usort($entries, static fn (RosterEntry $one, RosterEntry $other): int => self::compare(self::keyOf($one), self::keyOf($other)));

        return $entries;
    }

    /**
     * One page of the roster at a moment, kept to one area at the top or not, and the read recorded on the
     * audit path with how many people the page holds. The caller is inside the operation's transaction.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  ?Area  $area  The area at the top it is kept to; null for the whole building.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return Page<RosterEntry>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page, ?Area $area, \DateTimeImmutable $at): Page|Refusal
    {
        $after = null;
        if ($page->cursor !== null) {
            $after = $this->opened($page->cursor);
            if ($after === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        $entries = $this->at($at);
        if ($area !== null) {
            $entries = array_values(array_filter($entries, static fn (RosterEntry $entry): bool => $entry->area->id === $area->id));
        }
        $whole = count($entries);
        if ($after !== null) {
            $entries = array_values(array_filter($entries, static fn (RosterEntry $entry): bool => self::compare(self::keyOf($entry), $after) > 0));
        }
        $items = array_slice($entries, 0, $page->limit);
        $next = null;
        if (count($entries) > $page->limit) {
            [$name, $personId] = self::keyOf($items[count($items) - 1]);
            $next = $this->pager->seal(new Cursor([self::NAME => $name, self::PERSON => $personId]));
        }
        $this->audit->recordRosterRead(count($items), $area?->public_id);

        return Page::counted($items, $next, $page, $whole);
    }

    /**
     * The last person's place a cursor names, when this server sealed it for this list.
     *
     * @param  string  $sealed  The cursor as sent.
     * @return ?array{0: string, 1: string}
     */
    private function opened(string $sealed): ?array
    {
        $parameters = $this->pager->open($sealed)?->toArray() ?? [];
        $name = $parameters[self::NAME] ?? null;
        $personId = $parameters[self::PERSON] ?? null;

        return is_string($name) && is_string($personId) && count($parameters) === 2 ? [$name, $personId] : null;
    }

    /**
     * An entry's place in the roster's order: the person's display name, then their id.
     *
     * @param  RosterEntry  $entry  The entry.
     * @return array{0: string, 1: string}
     */
    private static function keyOf(RosterEntry $entry): array
    {
        return [$entry->person->display_name, $entry->person->public_id];
    }

    /**
     * The order of two places: by the name without regard to case, then by the name exactly, then by the id.
     *
     * @param  array{0: string, 1: string}  $one  The first.
     * @param  array{0: string, 1: string}  $other  The second.
     */
    private static function compare(array $one, array $other): int
    {
        return [mb_strtolower($one[0]), $one[0], $one[1]] <=> [mb_strtolower($other[0]), $other[0], $other[1]];
    }
}
