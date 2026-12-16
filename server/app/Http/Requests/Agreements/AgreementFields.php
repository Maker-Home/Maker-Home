<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

use App\Http\Requests\OneLine;
use App\Support\Api\InputIdNames;

/**
 * The rules the agreements part's form requests share (docs/design.md AGR-1, AGR-2, SEC-17): the shape of
 * a document's id, the length of a name, the bounds of a signature's lifetime, and the check beyond the
 * rules that keeps a blank name as signed from being kept for good as evidence.
 */
final class AgreementFields
{
    /** The public id of a document that must be signed: a public id. */
    public const string DOCUMENT_ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /** The most characters a name has. */
    public const string NAME_MAX = 'max:200';

    /** The longest a signature counts, in days: a hundred years. */
    public const string LIFETIME_MAX = 'max:36525';

    /** A day, as a paper signed on it gives it. */
    public const string DAY_FORMAT = 'date_format:Y-m-d';

    /** A person's public id, as the body names a guardian. */
    public const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /** A name as signed is one line. */
    public const string ONE_LINE = OneLine::PATTERN;

    /**
     * What is wrong with a name as signed beyond its rules, or null: it holds a letter, of any script,
     * and no line feed, its last character included, which the rule's `$` would let through.
     *
     * @param  string  $name  The name as it arrived.
     */
    public static function nameAsSignedProblem(string $name): ?string
    {
        return preg_match('/^[^\r\n]*\p{L}[^\r\n]*$/uD', $name) === 1 ? null : 'A name as signed is one line that holds at least one letter.';
    }
}
