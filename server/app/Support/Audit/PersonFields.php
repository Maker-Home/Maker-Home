<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Enums\Catalogue\VisibilityClass;
use Illuminate\Support\Str;

/**
 * Which of a record's sensitive fields are fields of a person, and whose (docs/design.md AUD-7, AUD-9):
 * whoever may see such a field on that person today, by its visibility class, reads its before and after
 * in the trail. A record declares it on its model, beside its audit classes; a sensitive field it does
 * not name here shows its kept-apart values to nobody.
 *
 * The person is the record itself (a person's own record), or the one a reference field of the record
 * names, read from the trail as it stood at each entry, so a record that is gone, or that moved to
 * another person, is still read for the person it belonged to then.
 */
final readonly class PersonFields
{
    /**
     * @param  array<string, list<PersonField>>  $fields  Each sensitive column that is a field of the person, by column name, with
     *                                                    every answer field that can carry its value: a caller reads it only who may
     *                                                    see all of them, so a value that is one field's at one time and another's at
     *                                                    another is never shown to a caller who may see only one.
     * @param  ?string  $personColumn  The reference column that names the person (`person_id`); null when the record is the person.
     */
    public function __construct(
        public array $fields,
        public ?string $personColumn = null,
    ) {}

    /**
     * The visibility classes a caller must see to read a field as the trail names it, by the camelCase of
     * its column, in an entry made while the record stood as given; none for a field that is not one of
     * the person's, which nobody reads. An answer field that carries the value only in one state counts
     * only where the record was in it.
     *
     * @param  string  $field  The field, as an entry names it (`dateOfBirth`).
     * @param  array<string, mixed>  $state  The record's ordinary fields as they stood at the entry, by the camelCase of their columns.
     * @return list<VisibilityClass>
     *
     * @throws \LogicException When a declared field's resource property declares no visibility class.
     */
    public function classesOf(string $field, array $state = []): array
    {
        foreach ($this->fields as $column => $declared) {
            if (Str::camel($column) === $field) {
                $classes = [];
                foreach ($declared as $answered) {
                    if ($answered->onlyWhere !== null && ($state[Str::camel($answered->onlyWhere)] ?? null) !== true) {
                        continue;
                    }
                    $session = $answered->visibilityClass();
                    $classes[$session->value] = $session;
                }

                return array_values($classes);
            }
        }

        return [];
    }

    /**
     * The yes-or-no fields whose state at an entry decides which classes a field is read under, by the
     * camelCase of their columns.
     *
     * @return list<string>
     */
    public function stateFields(): array
    {
        $fields = [];
        foreach ($this->fields as $declared) {
            foreach ($declared as $answered) {
                if ($answered->onlyWhere !== null) {
                    $fields[Str::camel($answered->onlyWhere)] = true;
                }
            }
        }

        return array_keys($fields);
    }

    /**
     * The field of the trail's entries that names the person, by the camelCase of its column; null when
     * the record is the person.
     */
    public function personField(): ?string
    {
        return $this->personColumn === null ? null : Str::camel($this->personColumn);
    }
}
