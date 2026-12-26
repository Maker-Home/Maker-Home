<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Enums\People\ProfileFieldType;
use App\Models\People\ProfileField as ProfileFieldRecord;
use App\Models\People\ProfileFieldValue as ProfileFieldValueRecord;
use App\Support\Contract\Example;

/**
 * One of a person's values of a field the organization defines (MEM-13): the field's key,
 * name and type, and the value in its type's form. Whether the person chose to show it in the website
 * directory is not here: only the person reads their choices, in their own listing (DIR-1), and others who
 * see the value do not.
 */
#[Example(['fieldKey' => 'tShirtSize', 'name' => 'T-shirt size', 'type' => 'choice', 'value' => 'L'])]
final readonly class ProfileFieldValue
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
     * The answer for a person's value of a field.
     *
     * @param  ProfileFieldRecord  $field  The field.
     * @param  ProfileFieldValueRecord  $value  The person's value of it.
     */
    public static function of(ProfileFieldRecord $field, ProfileFieldValueRecord $value): self
    {
        return new self($field->key, $field->name, $field->type, $value->value);
    }
}
