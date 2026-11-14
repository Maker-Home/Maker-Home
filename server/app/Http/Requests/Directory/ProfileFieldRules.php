<?php

declare(strict_types=1);

namespace App\Http\Requests\Directory;

use App\Services\People\ProfileFieldPathResolver;

/**
 * The rules the directory tag's form requests share (docs/design.md MEM-13, DIR-1, DIR-3): the shape of a
 * field's key, the length of a field's name and of a value, and how many values one call sets.
 */
final class ProfileFieldRules
{
    /** A key: a lower-case letter, then letters and digits, as a path names it. */
    public const string KEY_PATTERN = 'regex:/'.ProfileFieldPathResolver::KEY_PATTERN.'/';

    /** The most characters a field's name has. */
    public const string NAME_MAX = 'max:200';

    /** The most characters a value has. */
    public const string VALUE_MAX = 'max:1000';

    /** The most values one call sets. */
    public const int MOST_VALUES = 100;
}
