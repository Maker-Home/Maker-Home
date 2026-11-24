<?php

declare(strict_types=1);

namespace App\Support\People;

/**
 * One value of a person's own field, as a caller sets it (docs/design.md MEM-13): the field's key, and the
 * value in its type's JSON form, or null to clear it. It is held as sent: {@see ProfileFieldValueCheck}
 * holds it to the field's type when it is set.
 */
final readonly class ProfileFieldValueToSet
{
    /**
     * @param  string  $fieldKey  The field's key, as sent.
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The value as sent: a string, a number, true or false, or a list of strings in its type's form, though a caller may send any JSON value; null clears the value.
     */
    public function __construct(
        public string $fieldKey,
        public string|int|float|bool|array|null $value,
    ) {}
}
