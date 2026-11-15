<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\SearchCondition;

/**
 * How a condition of a search compares a field with its value (docs/design.md ADM-13;
 * {@see SearchCondition}). The conditions of one ask are joined by and.
 */
enum SearchConditionKind: string
{
    /** The field holds the value; for a list of text, the list holds it. */
    case Equals = 'equals';

    /** The field holds one of the values; for a list of text, the list holds one of them. */
    case OneOf = 'oneOf';

    /** The whole number in the field is greater than the value. */
    case Above = 'above';

    /** The whole number in the field is less than the value. */
    case Below = 'below';
}
