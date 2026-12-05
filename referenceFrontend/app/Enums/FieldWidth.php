<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How wide a field of a form is drawn, as wide as what goes in it (docs/codingStandards.md, Pages): the one
 * word a view gives `<x-field>`, never a measurement. The stylesheet holds the measurements
 * (public/assets/app.css, the field widths), and below the kit's small breakpoint every field takes the whole
 * width of its form.
 */
enum FieldWidth: string
{
    /** A date, a postal code, a state or region, a count, a country by two letters. */
    case Short = 'short';

    /** A phone, a city, a name, a relationship. */
    case Medium = 'medium';

    /** An email address, a line of an address, a legal or display name. */
    case Long = 'long';

    /** A text area, a sentence: the width a field has where none is given. */
    case Full = 'full';

    /**
     * The class the field's block carries; none for the full width.
     */
    public function className(): ?string
    {
        return match ($this) {
            self::Full => null,
            default => 'mh-field--'.$this->value,
        };
    }
}
