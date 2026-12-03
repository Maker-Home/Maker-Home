<?php

declare(strict_types=1);

namespace App\Contracts\EventGround;

use App\Http\Resources\Reference;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\EventGround\AreaFacts;
use App\Support\Refusal;

/**
 * How the events part reads the area an event is held in (docs/design.md EVT-25, ACC-29, D305): by its
 * public id, or by the row keys events hold, and the hold a save takes on an area while it checks for a
 * clash. Each read answers a retired area too, since an event that names one keeps it, except the list of
 * the areas a new event can be held in.
 */
interface AreaBook
{
    /**
     * The area a public id names, retired or not.
     *
     * @param  string  $areaId  The area's public id.
     * @return ?AreaFacts The area, with `retired` true where it is retired, or null where the id names no area.
     */
    public function find(string $areaId): ?AreaFacts;

    /**
     * The areas that row keys name, retired ones included, each with the address in force there. A key
     * that names no area is not among them.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, AreaFacts> Each area by its row key.
     */
    public function byKeys(array $keys): array;

    /**
     * The areas that public ids name, retired ones included, in one statement, with no address. An id that
     * names no area is not among them.
     *
     * @param  list<string>  $ids  The public ids.
     * @return array<string, AreaFacts> Each area by its public id.
     */
    public function byIds(array $ids): array;

    /**
     * Take an area's row for update until the caller's transaction ends, so that of two saves that check
     * the area at once, one waits for the other and then sees it.
     *
     * @param  int  $key  The area's row key.
     * @return bool False where the key names no area.
     */
    public function hold(int $key): bool;

    /**
     * One page of the areas an event can be held in: every area that is not retired, in service or not,
     * by name then id, each with its id and its name alone (EVT-25).
     *
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Reference>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function offered(PageRequest $page): Page|Refusal;

    /**
     * Every area an event can be held in, as {@see self::offered()} pages them, in one list: for a form
     * that offers them all at once, as an instructor's scheduling of a class does (EVT-11).
     *
     * @return list<Reference>
     */
    public function everyOffered(): array;
}
