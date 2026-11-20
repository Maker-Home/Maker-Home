<?php

declare(strict_types=1);

namespace App\Support\Hardware;

/**
 * A set-up code as a person typed it, put into the one form the server takes (docs/design.md HW-4):
 * `mhs_` and 12 characters in capitals. The server normalizes nothing, so the page does it before it
 * calls: spaces and dashes are removed, the 12 characters are put in capitals, and `mhs_` is put before
 * 12 characters typed without it. Anything else is sent as it then stands, and the server answers it.
 */
final class SetUpCode
{
    /** What the code begins with. */
    public const string PREFIX = 'mhs_';

    /** How many characters stand after the prefix. */
    private const int LENGTH = 12;

    /**
     * The code in the server's form.
     *
     * @param  string  $typed  What was typed.
     */
    public static function normalized(#[\SensitiveParameter] string $typed): string
    {
        $code = (string) preg_replace('/[\s\-]+/u', '', $typed);
        if (strncasecmp($code, self::PREFIX, strlen(self::PREFIX)) === 0) {
            return self::PREFIX.strtoupper(substr($code, strlen(self::PREFIX)));
        }
        if (strlen($code) === self::LENGTH) {
            return self::PREFIX.strtoupper($code);
        }

        return strtoupper($code);
    }
}
