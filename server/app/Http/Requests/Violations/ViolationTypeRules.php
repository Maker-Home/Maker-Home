<?php

declare(strict_types=1);

namespace App\Http\Requests\Violations;

use App\Support\Violations\ViolationTypeFields;

/**
 * The fields of a violation type as an admin sends them (docs/design.md VIO-1), and their bounds: a name of up
 * to 80 characters, a description of up to 500, points from 1 to 100, days from 1 to 3650, whether the person is
 * told, and what usually follows, of up to 500.
 */
trait ViolationTypeRules
{
    /**
     * The rules, each field required or left out as asked.
     *
     * @param  string  $presence  `required` for the fields a new type must have, `sometimes` for a change.
     * @return array<string, list<mixed>>
     */
    protected function typeRules(string $presence): array
    {
        return [
            'name' => [$presence, 'string', 'min:1', 'max:80', 'regex:/\S/'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'points' => [$presence, 'integer', 'min:1', 'max:100'],
            'countsForDays' => [$presence, 'integer', 'min:1', 'max:3650'],
            'personIsTold' => ['sometimes', 'boolean'],
            'usualConsequence' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    /**
     * The fields sent, each null where it was left out; a text's spaces at the ends removed.
     */
    public function fields(): ViolationTypeFields
    {
        $text = fn (string $field): ?string => $this->has($field) ? trim((string) $this->validated($field)) : null;
        $number = fn (string $field): ?int => $this->has($field) ? (int) $this->validated($field) : null;

        return new ViolationTypeFields(
            $text('name'),
            $text('description'),
            $number('points'),
            $number('countsForDays'),
            $this->has('personIsTold') ? (bool) $this->validated('personIsTold') : null,
            $text('usualConsequence'),
        );
    }
}
