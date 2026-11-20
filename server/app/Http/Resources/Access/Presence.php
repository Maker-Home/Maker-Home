<?php

declare(strict_types=1);

namespace App\Http\Resources\Access;

use App\Enums\Catalogue\Permission;
use App\Http\Resources\Areas\AreaSummary;
use App\Support\Access\AccessWords;
use App\Support\Access\RosterEntry;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * One person on the roster of who is in the building, as the API gives it (docs/design.md HW-10, SEC-67,
 * ACC-8): their display name shortened as a reader shows it, the area at the top they are in, and the
 * moment of their latest allowed scan. Nothing else of the person is here. Their id is given only to a
 * caller who may see people, so a who's-here screen never gets one.
 */
final readonly class Presence
{
    /**
     * @param  string  $name  The person's display name, shortened to fit a line as a reader shows it.
     * @param  AreaSummary  $area  The area at the top their latest allowed scan was in.
     * @param  \DateTimeInterface  $lastCheckAt  The moment of that scan.
     * @param  ?PublicId  $personId  The person's id. Given only to a caller who may see people (`members.person.view`).
     */
    public function __construct(
        public string $name,
        public AreaSummary $area,
        public \DateTimeInterface $lastCheckAt,
        #[ShownWith(Permission::MembersPersonView)] public ?PublicId $personId,
    ) {}

    /**
     * The answer for one person on the roster.
     *
     * @param  RosterEntry  $entry  The entry.
     */
    public static function of(RosterEntry $entry): self
    {
        return new self(
            AccessWords::shortName($entry->person->display_name),
            new AreaSummary($entry->area->publicId(), $entry->area->name),
            $entry->lastCheckAt,
            $entry->person->publicId(),
        );
    }
}
