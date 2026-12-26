<?php

declare(strict_types=1);

namespace App\Http\Resources\Access;

use App\Enums\Catalogue\Permission;
use App\Enums\Contract\StringFormat;
use App\Http\Resources\Reference;
use App\Support\Access\AccessWords;
use App\Support\Access\RosterEntry;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * One person on the roster of who is in the building, as the API gives it (HW-10, SEC-67,
 * ACC-8): their display name shortened as a reader shows it, the area at the top they are in, and the
 * moment of their latest allowed scan, and the address of the photo the roster shows of them where it shows one
 * (HW-14, MEM-13). Nothing else of the person is here. Their id is given only to a caller who may see
 * people, so a wall display never gets one.
 */
#[Example(['name' => 'Sam M.', 'lastCheckAt' => '2030-05-04T18:30:00Z', 'personId' => 'Lt4wQ9zN', 'photoUrl' => null])]
final readonly class Presence
{
    /**
     * @param  string  $name  The person's display name, shortened to fit a line as a reader shows it.
     * @param  Reference  $area  The area at the top their latest allowed scan was in.
     * @param  \DateTimeInterface  $lastCheckAt  The moment of that scan.
     * @param  ?PublicId  $personId  The person's id. Given only to a caller who may see people (`members.person.view`).
     * @param  ?string  $photoUrl  The address of the photo the roster shows of the person: readPresencePhoto for the photo's file on this server, the photo they gave, where they are known to be 18 or older. Null where none is shown. A replaced photo is a new file, so a changed photo is a new address.
     */
    public function __construct(
        public string $name,
        #[References('area')] public Reference $area,
        public \DateTimeInterface $lastCheckAt,
        #[ShownWith(Permission::MembersPersonView)] public ?PublicId $personId,
        #[Format(StringFormat::Uri)] public ?string $photoUrl,
    ) {}

    /**
     * The answer for one person on the roster.
     *
     * @param  RosterEntry  $entry  The entry.
     * @param  ?string  $photoUrl  The address of the photo the roster shows of them; null for none.
     */
    public static function of(RosterEntry $entry, ?string $photoUrl): self
    {
        return new self(
            AccessWords::shortName($entry->person->display_name),
            Reference::of($entry->area),
            $entry->lastCheckAt,
            $entry->person->publicId(),
            $photoUrl,
        );
    }
}
