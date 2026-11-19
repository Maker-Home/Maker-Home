<?php

declare(strict_types=1);

namespace App\Http\Requests;

/**
 * What one line of text is, as a field's rule says it: no control character anywhere, a line feed at its
 * end included, and at least one character that is not a space, so that a line of spaces alone is refused.
 * The look ahead refuses the line feed at the end that a bare `$` would let by, since a pattern of the
 * contract carries no flags. Every field that takes one line uses it.
 */
final class OneLine
{
    /** The rule. */
    public const string PATTERN = 'regex:/^(?!.*\n)[^\x00-\x1F\x7F]*[^\x00-\x20\x7F][^\x00-\x1F\x7F]*$/';
}
