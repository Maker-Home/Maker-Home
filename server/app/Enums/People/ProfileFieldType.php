<?php

declare(strict_types=1);

namespace App\Enums\People;

/**
 * The type of a field the organization defines (docs/design.md MEM-13): what a person's value of it is,
 * chosen when the field is made and never changed. A value is checked against it wherever it is set.
 */
enum ProfileFieldType: string
{
    /** One line of text. */
    case Text = 'text';

    /** A number, whole or decimal. */
    case Number = 'number';

    /** A day. */
    case Date = 'date';

    /** Yes or no. */
    case Boolean = 'boolean';

    /** One of the field's choices. */
    case Choice = 'choice';

    /** One or more of the field's choices. */
    case MultipleChoice = 'multipleChoice';

    /**
     * Whether a field of this type has a list of choices.
     */
    public function hasChoices(): bool
    {
        return $this === self::Choice || $this === self::MultipleChoice;
    }
}
