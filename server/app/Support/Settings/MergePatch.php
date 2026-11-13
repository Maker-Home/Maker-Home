<?php

declare(strict_types=1);

namespace App\Support\Settings;

/**
 * Changes a structured value in place, as JSON Merge Patch has it (RFC 7396): each property the patch
 * names replaces the value's own, a property set to null is removed, a property that is an object in the
 * patch changes the value's own the same way inside (a part that was not an object becomes one), and
 * everything the patch does not name is left as it is.
 *
 * Both sides are JSON as decoded with objects kept apart from lists ({@see SettingValues::tree()}): an
 * object is a `\stdClass`, a list a PHP list. A PHP array cannot tell `{"0": 5}` or `{}` from a list, so
 * an object keyed by numbers, and an empty object, are changed as the objects they are.
 */
final class MergePatch
{
    /**
     * The value with the patch applied.
     *
     * @param  scalar|array<array-key, mixed>|\stdClass|null  $value  The structured value now, as a JSON tree; anything but an object is replaced.
     * @param  \stdClass  $patch  What to change, as a JSON tree.
     */
    public static function apply(mixed $value, \stdClass $patch): \stdClass
    {
        $result = $value instanceof \stdClass ? clone $value : new \stdClass;
        foreach (get_object_vars($patch) as $name => $change) {
            if ($change === null) {
                unset($result->{$name});
            } elseif ($change instanceof \stdClass) {
                $result->{$name} = self::apply($result->{$name} ?? null, $change);
            } else {
                $result->{$name} = $change;
            }
        }

        return $result;
    }
}
