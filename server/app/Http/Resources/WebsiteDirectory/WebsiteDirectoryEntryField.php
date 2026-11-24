<?php

declare(strict_types=1);

namespace App\Http\Resources\WebsiteDirectory;

use App\Enums\People\ProfileFieldType;
use App\Support\WebsiteDirectory\ShownField;

/**
 * One value a website directory entry shows (docs/design.md DIR-1, DIR-3): a field's key, name and type, and
 * the value its person chose to show, in its type's form.
 */
final readonly class WebsiteDirectoryEntryField
{
    /**
     * @param  string  $fieldKey  The field's key.
     * @param  string  $name  The field's name.
     * @param  ProfileFieldType  $type  The field's type.
     * @param  string|int|float|bool|list<string>  $value  The value in its type's form: a string for text, a number for a number, a string YYYY-MM-DD for a date, true or false for yes or no, the choice's text for one choice, and a list of the choices' texts for several.
     */
    public function __construct(
        public string $fieldKey,
        public string $name,
        public ProfileFieldType $type,
        public string|int|float|bool|array $value,
    ) {}

    /**
     * The answer for a value shown.
     *
     * @param  ShownField  $field  The value.
     */
    public static function of(ShownField $field): self
    {
        return new self($field->key, $field->name, $field->type, $field->value);
    }
}
