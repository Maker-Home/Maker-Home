<?php

declare(strict_types=1);

namespace App\Support\Kit;

/**
 * Whether a part of a form fits a choice of that form, decided on the server as the page is drawn, by the
 * rule public/assets/formFits.js keeps after (`<x-fits>`, docs/codingStandards.md, Pages). A rule is
 * `name:value other`: the part fits while none of that name is chosen or the one chosen is listed. A check
 * box unticked is chosen with no value, so an empty value listed (`name:`) fits it. Several check boxes
 * sharing the name fit while any one whose value is listed is ticked. A part shown while a field is filled
 * fits while that field holds anything, spaces aside. A part shown while a number is not zero fits while
 * that field is empty or holds a number other than 0.
 *
 * The current value is what the form is drawn with: a string for a radio button, a select or one check
 * box (empty where it is unticked), a list of the values ticked for several check boxes, and null where
 * none of that name is chosen. True and false stand for one check box of the value 1, ticked and unticked.
 */
final readonly class Fits
{
    /** The mark of a part shown while a choice fits it. */
    public const string SHOWN_WHEN = 'data-mh-shown-when';

    /** The mark of a part shown while a field holds anything. */
    public const string SHOWN_WHEN_FILLED = 'data-mh-shown-when-filled';

    /** The mark of a part shown while a number field is empty or holds a number other than 0. */
    public const string SHOWN_WHEN_NOT_ZERO = 'data-mh-shown-when-not-zero';

    /** The mark of a part enabled while a choice fits it. */
    public const string ENABLED_WHEN = 'data-mh-enabled-when';

    /** The mark of the words that say why a part is disabled, shown only while it is. */
    public const string DISABLED_WORDS = 'data-mh-disabled-words';

    /**
     * Whether the current value of a choice fits a rule.
     *
     * @param  string  $rule  The rule, `name:value other`.
     * @param  string|int|bool|list<string|int>|null  $current  What the choice is drawn with.
     */
    public static function choice(string $rule, string|int|bool|array|null $current): bool
    {
        $split = strrpos($rule, ':');
        if ($split === false || $split < 1 || $current === null) {
            return true;
        }
        $values = explode(' ', substr($rule, $split + 1));
        if (is_array($current)) {
            $ticked = array_map('strval', $current);

            return array_intersect($ticked, $values) !== [] || in_array('', $values, true);
        }
        $value = match ($current) {
            true => '1',
            false => '',
            default => (string) $current,
        };

        return in_array($value, $values, true);
    }

    /**
     * Whether a field holds anything, spaces aside.
     *
     * @param  string|int|null  $current  What the field is drawn with.
     */
    public static function filled(string|int|null $current): bool
    {
        return trim((string) $current) !== '';
    }

    /**
     * Whether a number field is empty or holds a number other than 0, spaces aside.
     *
     * @param  string|int|null  $current  What the field is drawn with.
     */
    public static function notZero(string|int|null $current): bool
    {
        $typed = trim((string) $current);

        return $typed === '' || ! is_numeric($typed) || (float) $typed !== 0.0;
    }

    /**
     * The marks a part shown while a choice fits it is written with: the rule for the script and, where
     * it does not fit, `hidden`. None for no rule.
     *
     * @param  ?string  $rule  The rule, `name:value other`, or null for a part always shown.
     * @param  string|int|bool|list<string|int>|null  $current  What the choice is drawn with.
     */
    public static function shownMarks(?string $rule, string|int|bool|array|null $current): string
    {
        if ($rule === null) {
            return '';
        }

        return ' '.self::SHOWN_WHEN.'="'.e($rule).'"'.(self::choice($rule, $current) ? '' : ' hidden');
    }
}
