<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Services\People\ProfileFieldPathResolver;
use App\Support\People\ProfileFieldValueToSet;

/**
 * The rules the profile fields' form requests share (docs/design.md MEM-13, DIR-1, DIR-3): the shape of a
 * field's key, the length of a field's name, how many values one call sets, and how the values sent are
 * read.
 */
final class ProfileFieldRules
{
    /** A key: a lower-case letter, then letters and digits, as a path names it. */
    public const string KEY_PATTERN = 'regex:/'.ProfileFieldPathResolver::KEY_PATTERN.'/';

    /** The one key a new field cannot take: a client's address for the page that makes a field ends in it. */
    public const string RESERVED_KEY = 'new';

    /** The refusal of the reserved key. */
    public const string RESERVED_KEY_REFUSED = 'You can\'t use new as a key. Choose another key.';

    /** The most characters a field's name has. */
    public const string NAME_MAX = 'max:200';

    /** The most values one call sets. */
    public const int MOST_VALUES = 100;

    /**
     * Whether an input key, in dot form, is inside a value of a list of values: the items of a list sent
     * as a value are the value's own, held to its field's type where it is set.
     *
     * @param  string  $inputKey  The key.
     * @param  string  $list  The list's name.
     */
    public static function isInsideValue(string $inputKey, string $list): bool
    {
        return preg_match('/^'.preg_quote($list, '/').'\.\d+\.value\./', $inputKey) === 1;
    }

    /**
     * The choices sent, each as sent; null where none were sent.
     *
     * @param  ApiRequest  $request  The request, validated, whose `choices` are read.
     * @return ?list<string>
     */
    public static function choicesSent(ApiRequest $request): ?array
    {
        $sent = $request->validated('choices');

        return is_array($sent) ? array_values(array_map(strval(...), array_filter($sent, is_string(...)))) : null;
    }

    /**
     * The values a list sent asks to set, in the order sent, each value as sent.
     *
     * @param  ApiRequest  $request  The request, validated.
     * @param  string  $list  The name of the list of values: objects with `fieldKey` and `value`.
     * @return list<ProfileFieldValueToSet>
     */
    public static function valuesToSet(ApiRequest $request, string $list): array
    {
        $sent = $request->validated($list);
        $values = [];
        foreach (is_array($sent) ? $sent : [] as $value) {
            if (is_array($value)) {
                $given = $value['value'] ?? null;
                $values[] = new ProfileFieldValueToSet((string) ($value['fieldKey'] ?? ''), is_string($given) || is_int($given) || is_float($given) || is_bool($given) || is_array($given) ? $given : null);
            }
        }

        return $values;
    }
}
