<?php

declare(strict_types=1);

namespace App\Support\People;

/**
 * One value of a person's own field, as a caller sets it (docs/design.md MEM-13): the field's key, and the
 * text, or null to clear it.
 */
final readonly class ProfileFieldValueToSet
{
    /**
     * @param  string  $fieldKey  The field's key, as sent.
     * @param  ?string  $value  The text; null clears the value.
     */
    public function __construct(
        public string $fieldKey,
        public ?string $value,
    ) {}
}
