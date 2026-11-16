<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * A value of one of the contract's lists as a page shows it: `chatDirectMessage` reads "Chat direct
 * message", `guardianMissing` "Guardian missing". A value a newer server sends that this frontend's
 * client does not know reads the same way, from its text. A value that says kind reads type, the word a
 * person knows: `lineKind` reads "Line type".
 */
final class Words
{
    /**
     * The value in words, its first letter capital.
     *
     * @param  \BackedEnum|string  $value  The value, as a case of the client's enum or as the text the API sent.
     */
    public static function of(\BackedEnum|string $value): string
    {
        $text = $value instanceof \BackedEnum ? (string) $value->value : $value;
        $spaced = strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', ltrim($text, '-')));
        $spaced = (string) preg_replace(['/\bkind\b/', '/\bkinds\b/'], ['type', 'types'], $spaced);

        return ucfirst($spaced);
    }
}
