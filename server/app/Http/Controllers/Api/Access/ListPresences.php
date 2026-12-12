<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Access;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Access\ListPresencesRequest;
use App\Http\Resources\Access\Presence;
use App\Http\Resources\Access\PresenceList;
use App\Services\Access\BuildingRoster;
use App\Services\Access\RosterPhotos;
use App\Services\Areas\Areas;
use App\Support\Access\RosterEntry;
use App\Support\Files\PictureAddresses;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;

/**
 * Read who is in the building (docs/design.md HW-10, SEC-67, R592): everyone with an allowed scan at a
 * door or a tool in an area at the top within the setting `buildingPresenceSeconds`, by display name, each
 * named as a reader names them and with the area they are in, the moment of their latest scan and the photo shown of them. It is
 * read from the access record when asked, and nothing is stored. A wall display showing who's here reads it, and so does
 * whoever holds its permission, with a personal token and an integration key alike.
 */
final readonly class ListPresences
{
    /**
     * @param  BuildingRoster  $roster  The roster.
     * @param  Areas  $areas  The area a filter names.
     * @param  ClockInterface  $clock  The moment it is read at.
     * @param  RosterPhotos  $photos  The photos the roster shows.
     * @param  PictureAddresses  $addresses  The address of each photo.
     */
    public function __construct(
        private BuildingRoster $roster,
        private Areas $areas,
        private ClockInterface $clock,
        private RosterPhotos $photos,
        private PictureAddresses $addresses,
    ) {}

    /**
     * One page of the roster.
     *
     * @param  ListPresencesRequest  $request  The filter and the page.
     * @return PresenceList|Refusal A refusal with code `unknownReference` for a filter on an area that is not
     *                              there or is inside another, or `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListPresencesRequest $request): PresenceList|Refusal
    {
        $area = null;
        if ($request->areaId() !== null) {
            $area = $this->areas->record($request->areaId());
            if ($area === null || $area->parent_id !== null) {
                return new Refusal(RefusalCode::UnknownReference, 'Choose a building or a site, not an area inside one.', 'areaId names no area at the top.', ['areaId' => 'No area at the top has this id.']);
            }
        }
        $page = $this->roster->page($request->page(), $area, \DateTimeImmutable::createFromInterface($this->clock->now()));
        if ($page instanceof Refusal) {
            return $page;
        }

        $photos = $this->photos->fileIdsOf($page->items);

        return new PresenceList(array_map(fn (RosterEntry $entry): Presence => Presence::of($entry, isset($photos[$entry->person->id]) ? $this->addresses->ofPresencePhoto($photos[$entry->person->id]) : null), $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
