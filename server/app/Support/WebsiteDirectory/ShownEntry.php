<?php

declare(strict_types=1);

namespace App\Support\WebsiteDirectory;

use App\Models\People\Person;

/**
 * What the website directory shows of one person now (docs/design.md DIR-1, DIR-4): only what they chose,
 * only while they are listed, in good standing or grace and known to be 18 or older (D231).
 */
final readonly class ShownEntry
{
    /**
     * @param  Person  $person  The person.
     * @param  bool  $photo  Whether their photo shows.
     * @param  list<ShownField>  $fields  The values that show, in the fields' key order.
     * @param  ?string  $photoUrl  The address of the photo that shows; null where none does.
     */
    public function __construct(
        public Person $person,
        public bool $photo,
        public array $fields,
        public ?string $photoUrl = null,
    ) {}

    /**
     * Whether every word is found, ignoring case, in the name or in a value it shows, as each value's texts
     * are matched ({@see ShownField::texts()}).
     *
     * @param  list<string>  $words  The words searched for.
     */
    public function matches(array $words): bool
    {
        $shown = [$this->person->display_name, ...array_merge(...array_map(static fn (ShownField $field): array => $field->texts(), $this->fields))];
        foreach ($words as $word) {
            $found = false;
            foreach ($shown as $text) {
                $found = $found || mb_stripos($text, $word) !== false;
            }
            if (! $found) {
                return false;
            }
        }

        return true;
    }
}
