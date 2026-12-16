<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Sessions\PracticeIds;

/**
 * The id a record is known by outside the server (docs/design.md SEC-10, SSO-12).
 *
 * Exactly {@see LENGTH} characters of `0-9`, `A-Z` and `a-z`, each drawn from random bytes, kept in a record's
 * `public_id` column. It is never a counter and never a database key, so nobody can count records or guess the
 * next one. A value object: two ids are the same id when their text is the same.
 *
 * Each character comes from one byte by rejection sampling: a byte below {@see USABLE_BELOW}, the largest
 * multiple of 62 a byte holds (4 × 62 = 248), gives the character at its value modulo 62, and a byte at or above
 * it is dropped and the next one taken. So every character is as likely as every other, with no bias from the
 * modulo. An id that would begin with {@see RESERVED_PREFIX} is dropped whole and drawn again: ids that begin so
 * are the code's own fixed ids ({@see PracticeIds}), which no drawn id may be.
 *
 * Made only by {@see PublicIdGenerator}, derived from a message under a key with {@see derived()}, or read back
 * with {@see fromText()}, which refuses anything that is not the shape a generator writes.
 */
final readonly class PublicId
{
    /** The length of every id, in characters. Every pattern that checks an id reads it. */
    public const int LENGTH = 8;

    /** The digits, in order of value. */
    public const string ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    /** The shape of an id: exactly {@see LENGTH} characters of {@see ALPHABET}. */
    public const string PATTERN = '/\A[0-9A-Za-z]{'.self::LENGTH.'}\z/';

    /** What the code's own fixed ids begin with, and no drawn id does. */
    public const string RESERVED_PREFIX = 'p0';

    /** The bytes below it give a character; those at or above it are dropped. */
    private const int USABLE_BELOW = 248;

    /**
     * @param  string  $value  The characters, already checked.
     */
    private function __construct(public string $value) {}

    /**
     * An id drawn from a source of random bytes, asked for as many as it still needs each time.
     *
     * @param  \Closure(int<1, max>): string  $bytes  Gives that many random bytes.
     */
    public static function fromStream(\Closure $bytes): self
    {
        do {
            $characters = '';
            while (($wanted = self::LENGTH - strlen($characters)) > 0) {
                $characters .= self::charactersOf($bytes($wanted));
            }
            $characters = substr($characters, 0, self::LENGTH);
        } while (str_starts_with($characters, self::RESERVED_PREFIX));

        return new self($characters);
    }

    /**
     * The id some given bytes make, for a fixed id in a fixture or a test.
     *
     * @param  string  $bytes  Enough bytes that at least {@see LENGTH} are usable, the first of them not making {@see RESERVED_PREFIX}.
     *
     * @throws \InvalidArgumentException When too few of them are usable, or the id they make begins with {@see RESERVED_PREFIX}.
     */
    public static function fromBytes(string $bytes): self
    {
        $offset = 0;
        $usable = 0;

        return self::fromStream(static function (int $count) use ($bytes, &$offset, &$usable): string {
            if ($offset >= strlen($bytes)) {
                throw new \InvalidArgumentException($usable >= self::LENGTH
                    ? 'The bytes given make an id that begins with '.self::RESERVED_PREFIX.', which no record\'s id may, and none are left to draw another.'
                    : 'Too few of the bytes given are usable to make a public id.');
            }
            $taken = substr($bytes, $offset, $count);
            $offset += $count;
            $usable += strlen(self::charactersOf($taken));

            return $taken;
        });
    }

    /**
     * The id a message makes under a key: the same every time, and as hard to guess as a drawn one without the
     * key. Its bytes are the keyed SHA-256 of a counter and the message, the counter rising until enough are
     * usable.
     *
     * @param  string  $message  What the id is of.
     * @param  string  $key  The key it is made under.
     */
    public static function derived(string $message, string $key): self
    {
        $counter = 0;
        $waiting = '';

        return self::fromStream(static function (int $count) use ($message, $key, &$counter, &$waiting): string {
            if (strlen($waiting) < $count) {
                $waiting .= hash_hmac('sha256', $counter."\x1F".$message, $key, true);
                $counter++;
            }
            $taken = substr($waiting, 0, $count);
            $waiting = substr($waiting, $count);

            return $taken;
        });
    }

    /**
     * Read an id that arrived from outside, in a path or a body.
     *
     * @param  string  $text  The id as given.
     * @return self|Refusal A refusal with code `invalidArgument` when the text is not the shape of an id.
     */
    public static function fromText(string $text): self|Refusal
    {
        if (preg_match(self::PATTERN, $text) !== 1) {
            return new Refusal(
                RefusalCode::InvalidArgument,
                'That id is not one this system gives out.',
                'A public id is exactly '.self::LENGTH.' characters from 0-9, A-Z and a-z.',
            );
        }

        return new self($text);
    }

    /**
     * Whether a text is the shape of an id.
     *
     * @param  string  $text  The text.
     */
    public static function isWellFormed(string $text): bool
    {
        return preg_match(self::PATTERN, $text) === 1;
    }

    /**
     * Whether two ids are the same id.
     *
     * @param  PublicId  $other  The id to compare with.
     */
    public function equals(PublicId $other): bool
    {
        return hash_equals($this->value, $other->value);
    }

    /**
     * The characters some random bytes give: one for each usable byte, none for a byte dropped.
     *
     * @param  string  $bytes  The bytes.
     */
    private static function charactersOf(string $bytes): string
    {
        $characters = '';
        foreach ($bytes === '' ? [] : str_split($bytes) as $byte) {
            $value = ord($byte);
            if ($value < self::USABLE_BELOW) {
                $characters .= self::ALPHABET[$value % 62];
            }
        }

        return $characters;
    }
}
