<?php

declare(strict_types=1);

namespace App\Support\People;

/**
 * An email address in part (docs/design.md AGR-6, EVT-11): enough for its owner to know it as theirs, and
 * no more for whoever reads it over their shoulder. The first letter of the name, •••, @, the first letter
 * of the domain, •••, and the domain from its last dot: `s•••@g•••.com`. The one form, wherever an address
 * is shown in part.
 */
final class MaskedEmail
{
    /** What stands for the letters left out. */
    private const string HIDDEN = '•••';

    /**
     * The address in part.
     *
     * @param  string  $address  The whole address.
     */
    public static function of(string $address): string
    {
        $at = mb_strrpos($address, '@');
        $name = $at === false ? $address : mb_substr($address, 0, $at);
        $domain = $at === false ? '' : mb_substr($address, $at + 1);
        $dot = mb_strrpos($domain, '.');

        return mb_substr($name, 0, 1).self::HIDDEN.'@'.mb_substr($domain, 0, 1).self::HIDDEN.($dot === false || $dot === 0 ? '' : mb_substr($domain, $dot));
    }
}
