<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

use App\Services\Agreements\AgreementPathResolver;

/**
 * The rules the agreements part's form requests share (docs/design.md AGR-1, AGR-2, SEC-17): the shape of
 * a key, the length of a name and of a text, the bounds of a signature's lifetime, and the checks beyond
 * the rules that keep a blank name as signed or a blank text from being kept for good as evidence.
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

    /** A day, as a paper signed on it gives it. */
    public const string DAY_FORMAT = 'date_format:Y-m-d';

    /** A person's public id, as the body names a guardian. */
    public const string ID_PATTERN = 'regex:/^[A-Za-z0-9]{22,64}$/';

    /** A name as signed is one line: no line feed and no carriage return anywhere in it. */
    public const string ONE_LINE = 'regex:/^[^\r\n]+$/';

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

    /**
     * What is wrong with a version's text beyond its rules, or null: it holds something other than white
     * space.
     *
     * @param  string  $text  The text as it arrived.
     */
    public static function textProblem(string $text): ?string
    {
        return preg_match('/[^\s\p{Z}]/u', $text) === 1 ? null : 'An agreement\'s text holds more than white space.';
    }
}
