<?php

declare(strict_types=1);

namespace App\Support\Programs;

use App\Enums\Programs\InstructorEditableField;

/**
 * One item of a program's list of the fields its instructors may set for its students (docs/design.md
 * EVT-1): a built-in field, or one of the organization's fields named by its key.
 */
final readonly class EditableFieldItem
{
    /**
     * @param  InstructorEditableField  $field  The field.
     * @param  ?string  $profileFieldKey  The key of the organization's field, present exactly where the field is `profileField`.
     */
    public function __construct(
        public InstructorEditableField $field,
        public ?string $profileFieldKey = null,
    ) {}

    /**
     * What tells this item from every other of a list: the field, and for one of the organization's its key.
     */
    public function identity(): string
    {
        return $this->field === InstructorEditableField::ProfileField ? 'profileField:'.$this->profileFieldKey : $this->field->value;
    }
}
