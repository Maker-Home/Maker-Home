<?php

declare(strict_types=1);

namespace App\Support\Kit;

/**
 * The letters in the round mark of the account menu: the first letter of the first two words of the
 * person's name, as the API answers it, in capitals. A name with no letter gives none, and the mark then
 * shows the icon of a person.
 */
final readonly class AccountMark
{
    /**
     * The mark's letters.
     *
     * @param  ?string  $name  The person's name; null where the page reads none.
     * @return string One or two letters, or empty.
     */
    public static function initials(?string $name): string
    {
        $letters = '';
        foreach (preg_split('/\s+/u', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (preg_match('/\p{L}/u', $word, $letter) === 1) {
                $letters .= mb_strtoupper($letter[0]);
            }
            if (mb_strlen($letters) === 2) {
                break;
            }
        }

        return $letters;
    }
}
