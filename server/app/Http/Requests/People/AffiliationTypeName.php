<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\OneLine;

/**
 * The rule the affiliation types' form requests share (docs/design.md MEM-23): how a type's name is sent.
 */
final class AffiliationTypeName
{
    /** The rules of a type's name: one line of 1 to 80 characters. */
    public const array RULES = ['required', 'string', 'min:1', 'max:80', OneLine::PATTERN];
}
