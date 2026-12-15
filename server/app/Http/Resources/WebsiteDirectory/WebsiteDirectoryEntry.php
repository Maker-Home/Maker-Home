<?php

declare(strict_types=1);

namespace App\Http\Resources\WebsiteDirectory;

use App\Enums\Contract\StringFormat;
use App\Http\Resources\Reference;
use App\Support\Contract\Format;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\PublicId;
use App\Support\WebsiteDirectory\ShownEntry;

/**
 * One person as the website directory shows them (docs/design.md DIR-1 to DIR-4, D298): their name and
 * what they chose to show of the rest, their pronouns among their values where the organization offers
 * such a field, and the programs they have completed, and nothing else. It never holds an email address.
 * What it holds is decided by the person's own choices, read in one place, and not by the caller's roles:
 * it is given only to a member in good standing or grace, of a person listed, in good standing or grace
 * and known to be 18 or older (D231).
 */
final readonly class WebsiteDirectoryEntry
{
    /**
     * @param  PublicId  $personId  The person.
     * @param  string  $name  Their display name.
     * @param  ?string  $photoUrl  The address of their photo where it shows, read by its own operation, whose query changes when the photo does, so a changed photo is a new address; null where none shows.
     * @param  list<WebsiteDirectoryEntryField>  $fields  The values they chose to show, in the fields' key order.
     * @param  ?list<Reference>  $completedPrograms  The programs they have completed, by name. Given by the read of the entry alone. Empty while completing a program is not recorded.
     */
    public function __construct(
        public PublicId $personId,
        public string $name,
        #[Format(StringFormat::Uri)] public ?string $photoUrl,
        public array $fields,
        /** @var list<Reference>|null The programs they have completed, by name. Given by the read of the entry alone. Empty while completing a program is not recorded. */
        #[ReadAlone] #[References('program')] public ?array $completedPrograms,
    ) {}

    /**
     * The answer for what the website directory shows of a person, as the read of their entry gives it. Nothing
     * records yet that a person completed a program, so the list of their completed programs is empty.
     *
     * @param  ShownEntry  $entry  What it shows.
     */
    public static function of(ShownEntry $entry): self
    {
        return new self($entry->person->publicId(), $entry->person->display_name, $entry->photoUrl, array_map(WebsiteDirectoryEntryField::of(...), $entry->fields), []);
    }

    /**
     * The answer for what the website directory shows of a person, as a row of a search gives it: without the
     * field the read gives alone.
     *
     * @param  ShownEntry  $entry  What it shows.
     */
    public static function row(ShownEntry $entry): self
    {
        return new self($entry->person->publicId(), $entry->person->display_name, $entry->photoUrl, array_map(WebsiteDirectoryEntryField::of(...), $entry->fields), null);
    }
}
