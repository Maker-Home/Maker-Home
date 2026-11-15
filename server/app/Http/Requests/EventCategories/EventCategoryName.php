<?php

declare(strict_types=1);

namespace App\Http\Requests\EventCategories;

/**
 * The rule the eventCategories tag's form requests share (docs/design.md EVT-29): how a category's name is sent.
 */
final class EventCategoryName
{
    /** The rules of a category's name: text of one character or more, up to 200. */
    public const array RULES = ['required', 'string', 'min:1', 'max:200'];
}
