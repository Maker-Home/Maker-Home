<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\Catalogue\RefusalCode;

/**
 * The id a record is known by outside the server (docs/design.md SEC-10, SSO-12).
 *
 * 128 random bits written as exactly 22 base62 characters (`0-9`, `A-Z`, `a-z`), kept in a record's
 * `public_id` column. It is never a counter and never a database key, so nobody can count records or
 * guess the next one. A value object: two ids are the same id when their text is the same.
 *
 * Made only by {@see PublicIdGenerator} or read back with {@see fromText()}, which refuses anything that
 * is not the shape a generator writes.
 */
final readonly class PublicId
{
    /** The length of every id, in characters. */
    public const int LENGTH = 22;

    /** The digits, in order of value. */
    public const string ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    /**
     * @param  string  $value  The 22 characters, already checked.
     */
    private function __construct(public string $value) {}

    /**
     * The id for 128 bits.
     *
     * @param  string  $randomBits  Exactly 16 bytes.
     *
     * @throws \InvalidArgumentException When the input is not 16 bytes.
     */
    public static function fromBits(string $randomBits): self
    {
        if (strlen($randomBits) !== 16) {
            throw new \InvalidArgumentException('A public id is made from exactly 16 bytes.');
        }

        // Long division of the 16-byte big-endian number by 62, one base62 digit per pass.
        /** @var list<int> $digitValues */
        $digitValues = array_values((array) unpack('C*', $randomBits));
        $characters = '';
        for ($position = 0; $position < self::LENGTH; $position++) {
            $remainder = 0;
            foreach ($digitValues as $index => $byteValue) {
                $accumulated = ($remainder << 8) | $byteValue;
                $digitValues[$index] = intdiv($accumulated, 62);
                $remainder = $accumulated % 62;
            }
            $characters = self::ALPHABET[$remainder].$characters;
        }

        return new self($characters);
    }

    /**
     * Read an id that arrived from outside, in a path or a body.
     *
     * @param  string  $text  The id as given.
     * @return self|Refusal A refusal with code `invalidArgument` when the text is not 22 base62 characters.
     */
    public static function fromText(string $text): self|Refusal
    {
        if (preg_match('/^[0-9A-Za-z]{'.self::LENGTH.'}\z/', $text) !== 1) {
            return new Refusal(
                RefusalCode::InvalidArgument,
                'That id is not one this system gives out.',
                'A public id is exactly 22 characters from 0-9, A-Z and a-z.',
            );
        }

        return new self($text);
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
}
