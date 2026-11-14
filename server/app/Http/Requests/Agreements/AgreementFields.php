<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

use App\Services\Agreements\AgreementPathResolver;

/**
 * The rules the agreements part's form requests share (docs/design.md AGR-1): the shape of a key, the
 * length of a name and of a text, and the bounds of a signature's lifetime.
 */
final class AgreementFields
{
    /** A key: a lower-case letter, then letters and digits, as a path names it. */
    public const string KEY_PATTERN = 'regex:/'.AgreementPathResolver::KEY_PATTERN.'/';

    /** The most characters a name has. */
    public const string NAME_MAX = 'max:200';

    /** The most characters a version's text has. */
    public const string TEXT_MAX = 'max:200000';

    /** The longest a signature counts, in days: a hundred years. */
    public const string LIFETIME_MAX = 'max:36525';
}
