<?php

declare(strict_types=1);

namespace App\Support\Directory;

use App\Models\People\Person;

/**
 * What the directory shows of one person now (docs/design.md DIR-1, DIR-4, D187): only what they chose,
 * only while they are listed and in good standing or grace, and of a person not known to be an adult
 * nothing but the name.
 */
final readonly class ShownEntry
{
    /**
     * @param  Person  $person  The person.
     * @param  bool  $photo  Whether their photo shows.
     * @param  ?string  $email  The email address that shows; null where none does.
     * @param  list<ShownField>  $fields  The values that show, in the fields' key order.
     * @param  bool  $nameOnly  Whether it shows the name alone, whatever was chosen, because the person is not known to be an adult.
     */
    public function __construct(
        public Person $person,
        public bool $photo,
        public ?string $email,
        public array $fields,
        public bool $nameOnly,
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
