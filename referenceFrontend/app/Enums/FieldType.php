<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a field of the kit takes (<x-field>, docs/codingStandards.md, Pages): a line typed in one of the
 * browser's input types, a box of lines, a choice from a list, a box ticked or a switch, or a file.
 */
enum FieldType: string
{
    /** A line of text. */
    case Text = 'text';

    /** An email address. */
    case Email = 'email';

    /** A number. */
    case Number = 'number';

    /** A day. */
    case Date = 'date';

    /** A day and a time in one field. */
    case DateTime = 'datetime-local';

    /** A time of day. */
    case Time = 'time';

    /** A phone number. */
    case Tel = 'tel';

    /** A web address. */
    case Url = 'url';

    /** Words to search by. */
    case Search = 'search';

    /** A secret typed in, never drawn back. */
    case Password = 'password';

    /** Several lines of text. */
    case Textarea = 'textarea';

    /** One choice from a list. */
    case Select = 'select';

    /** A box ticked or left empty. */
    case Checkbox = 'checkbox';

    /** A box drawn as a switch, on or off. */
    case Switch = 'switch';

    /** A file chosen from the device. */
    case File = 'file';

    /**
     * Whether the field is drawn as a line of the browser's `<input>` that holds what was typed.
     */
    public function typed(): bool
    {
        return ! in_array($this, [self::Textarea, self::Select, self::Checkbox, self::Switch, self::File], true);
    }

    /**
     * Whether the field is a box ticked or a switch, drawn with its label after it.
     */
    public function ticked(): bool
    {
        return $this === self::Checkbox || $this === self::Switch;
    }
}
