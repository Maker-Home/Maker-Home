<?php

declare(strict_types=1);

namespace App\Support\Directory;

use App\Models\People\Person;

/**
 * What the directory shows of one person now (docs/design.md DIR-1, DIR-4): only what they chose,
 * only while they are listed, in good standing or grace and known to be 18 or older (D231).
 */
final readonly class ShownEntry
{
    /**
     * @param  Person  $person  The person.
     * @param  bool  $photo  Whether their photo shows.
     * @param  ?string  $email  The email address that shows; null where none does.
     * @param  list<ShownField>  $fields  The values that show, in the fields' key order.
     */
    public function __construct(
        public Person $person,
        public bool $photo,
        public ?string $email,
        public array $fields,
    ) {}

    /**
     * Whether every word is found, ignoring case, in the name or in a value it shows.
     *
     * @param  list<string>  $words  The words searched for.
     */
    public function matches(array $words): bool
    {
        $shown = [$this->person->name, ...array_map(static fn (ShownField $field): string => $field->value, $this->fields)];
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
