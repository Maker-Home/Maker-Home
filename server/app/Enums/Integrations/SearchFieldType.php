<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\SearchField;

/**
 * The type of a field of a search collection (docs/design.md ADM-13; {@see SearchField}): what a
 * document's value for it is.
 */
enum SearchFieldType: string
{
    /** Text. */
    case Text = 'text';

    /** A list of text. */
    case TextList = 'textList';

    /** A whole number. */
    case Integer = 'integer';

    /** Yes or no. */
    case Boolean = 'boolean';

    /**
     * Whether a value is of this type.
     *
     * @param  string|int|bool|array<mixed>  $value  The value, as a document holds it.
     */
    public function accepts(string|int|bool|array $value): bool
    {
        return match ($this) {
            self::Text => is_string($value),
            self::TextList => is_array($value) && array_is_list($value) && array_filter($value, static fn (mixed $item): bool => ! is_string($item)) === [],
            self::Integer => is_int($value),
            self::Boolean => is_bool($value),
        };
    }
}
