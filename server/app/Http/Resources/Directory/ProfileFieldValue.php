<?php

declare(strict_types=1);

namespace App\Http\Resources\Directory;

/**
 * One of a person's values of a field the organization defines (docs/design.md MEM-13, DIR-1): the
 * field's key and name, the value, and whether the person chose to show it in the directory.
 */
final readonly class ProfileFieldValue
{
    /**
     * @param  string  $fieldKey  The field's key.
     * @param  string  $name  The field's name.
     * @param  string  $value  The value.
     * @param  bool  $shownInDirectory  Whether the person chose to show it in the directory; it shows there only while the field is offered there and the person's listing shows.
     */
    public function __construct(
        public string $fieldKey,
        public string $name,
        public string $value,
        public bool $shownInDirectory,
    ) {}
}
