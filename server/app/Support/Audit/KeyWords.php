<?php

declare(strict_types=1);

namespace App\Support\Audit;

use Illuminate\Support\Str;

/**
 * A dotted key in the words a name in the trail gives it (docs/design.md AUD-7): the last part, split at its
 * capitals, the first letter up, so `events.signReminder` reads "Sign reminder".
 */
final class KeyWords
{
    /**
     * The words of a key.
     *
     * @param  string  $key  The key, its parts joined by dots, each part in camel case.
     */
    public static function of(string $key): string
    {
        return Str::ucfirst(Str::lower(Str::snake(Str::afterLast($key, '.'), ' ')));
    }
}
