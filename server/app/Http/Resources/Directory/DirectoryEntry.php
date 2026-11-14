<?php

declare(strict_types=1);

namespace App\Http\Resources\Directory;

use App\Support\Directory\ShownEntry;
use App\Support\PublicId;

/**
 * One person as the member directory shows them (docs/design.md DIR-1 to DIR-4, D187): their name and
 * what they chose to show of the rest, and nothing else. What it holds is decided by the person's own
 * choices, read in one place, and not by the caller's roles: it is given only to a member in good
 * standing or grace, of a person listed and in good standing or grace, and of a person not known to be an
 * adult it holds the name alone.
 */
final readonly class DirectoryEntry
{
    /**
     * @param  PublicId  $personId  The person.
     * @param  string  $name  Their name.
     * @param  bool  $hasPhoto  Whether their photo shows, read by its own operation.
     * @param  ?string  $email  The email address their messages go to, where they chose to show it; null otherwise.
     * @param  list<DirectoryEntryField>  $fields  The values they chose to show, in the fields' key order.
     */
    public function __construct(
        public PublicId $personId,
        public string $name,
        public bool $hasPhoto,
        public ?string $email,
        public array $fields,
    ) {}

    /**
     * The answer for what the directory shows of a person.
     *
     * @param  ShownEntry  $entry  What it shows.
     */
    public static function of(ShownEntry $entry): self
    {
        return new self($entry->person->publicId(), $entry->person->name, $entry->photo, $entry->email, array_map(DirectoryEntryField::of(...), $entry->fields));
    }
}
