<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

/**
 * One of a person's values of a field the organization defines (docs/design.md MEM-13): the field's key
 * and name, and the value. Whether the person chose to show it in the website directory is not here: only the
 * person reads their choices, in their own listing (DIR-1), and others who see the value do not.
 */
final readonly class ProfileFieldValue
{
    /**
     * @param  string  $fieldKey  The field's key.
     * @param  string  $name  The field's name.
     * @param  string  $value  The value.
     */
    public function __construct(
        public string $fieldKey,
        public string $name,
        public string $value,
    ) {}
}
