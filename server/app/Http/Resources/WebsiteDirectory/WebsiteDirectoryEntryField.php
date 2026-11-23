<?php

declare(strict_types=1);

namespace App\Http\Resources\WebsiteDirectory;

use App\Support\WebsiteDirectory\ShownField;

/**
 * One value a website directory entry shows (docs/design.md DIR-1, DIR-3): a field's key and name, and the value
 * its person chose to show.
 */
final readonly class WebsiteDirectoryEntryField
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

    /**
     * The answer for a value shown.
     *
     * @param  ShownField  $field  The value.
     */
    public static function of(ShownField $field): self
    {
        return new self($field->key, $field->name, $field->value);
    }
}
