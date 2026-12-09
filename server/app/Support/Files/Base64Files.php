<?php

declare(strict_types=1);

namespace App\Support\Files;

/**
 * A file sent as base64 in a JSON body, as a feedback report's screenshot and a reimbursement request's
 * receipts are (docs/design.md ADM-19, PAY-74): the standard alphabet, padded. It is checked a part at a time and
 * decoded a part at a time into a temporary file kept in memory, each part let go at once, so the bytes are held
 * once.
 */
final class Base64Files
{
    /** How many characters of base64 are decoded at a time: a whole number of groups of four, a megabyte of text. */
    private const int CHUNK = 4 * 262_144;

    /**
     * The length of the base64 of some bytes, padded.
     *
     * @param  int  $bytes  How many bytes.
     */
    public static function length(int $bytes): int
    {
        return 4 * intdiv($bytes + 2, 3);
    }

    /**
     * Whether a value is base64 of the standard alphabet, padded: its length a multiple of four, every character
     * but at most two `=` at its end of `A-Z`, `a-z`, `0-9`, `+` and `/`, and decoded as such, a part at a time.
     *
     * @param  string  $text  The value as sent.
     */
    public static function isBase64(string $text): bool
    {
        $length = strlen($text);
        if ($length === 0 || $length % 4 !== 0) {
            return false;
        }
        $padding = str_ends_with($text, '==') ? 2 : (str_ends_with($text, '=') ? 1 : 0);
        if (strspn($text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/', 0, $length - $padding) !== $length - $padding) {
            return false;
        }
        for ($at = 0; $at < $length; $at += self::CHUNK) {
            if (base64_decode(substr($text, $at, self::CHUNK), true) === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * A file's bytes, decoded a part at a time into a temporary file kept in memory, and rewound.
     *
     * @param  string  $text  The base64, checked by {@see isBase64()}.
     */
    public static function decoded(string $text): \SplFileObject
    {
        $file = new \SplTempFileObject(-1);
        for ($at = 0, $length = strlen($text); $at < $length; $at += self::CHUNK) {
            $file->fwrite((string) base64_decode(substr($text, $at, self::CHUNK), true));
        }
        $file->rewind();

        return $file;
    }
}
