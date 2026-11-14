<?php

declare(strict_types=1);

namespace Tests\Unit\PrintedCodes;

use App\Support\PrintedCodes\PrintedCodeText;
use App\Support\PublicId;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedRandomSource;

/**
 * The text of a printed code (docs/design.md ACC-4, SEC-10, LOG-3): `mhc_` and 43 characters of the public
 * ids' alphabet, written from exactly 32 random bytes with every bit kept, so two different draws are two
 * different codes; its fingerprint is the SHA-256 of the whole text; any other shape is no code; and a
 * dump never shows it.
 */
final class PrintedCodeTextTest extends TestCase
{
    public function test_a_code_is_mhc_and_43_letters_and_digits_from_32_random_bytes(): void
    {
        $random = new FixedRandomSource;
        $random->queue(str_repeat("\xff", 32));

        $text = PrintedCodeText::made($random)->text();

        $this->assertSame(47, strlen($text));
        $this->assertMatchesRegularExpression('/^mhc_[0-9A-Za-z]{43}$/', $text);
        $this->assertSame(str_repeat("\xff", 32), self::bytesOf(substr($text, 4)), 'The largest 256-bit number is written whole.');
    }

    public function test_every_bit_of_the_random_bytes_is_kept(): void
    {
        $texts = [];
        foreach ([str_repeat("\x00", 32), "\x01".str_repeat("\x00", 31), str_repeat("\x00", 31)."\x01", "\x80".str_repeat("\x00", 31)] as $bytes) {
            $random = new FixedRandomSource;
            $random->queue($bytes);
            $texts[] = PrintedCodeText::made($random)->text();
        }

        $this->assertSame('mhc_'.str_repeat('0', 43), $texts[0]);
        $this->assertCount(4, array_unique($texts));
        $random = new FixedRandomSource;
        $bytes = $random->bytes(32);
        $random->queue($bytes);
        $this->assertSame($bytes, self::bytesOf(substr(PrintedCodeText::made($random)->text(), 4)), 'The bytes read back whole.');
    }

    public function test_its_fingerprint_is_the_sha_256_of_the_whole_text_and_any_text_has_one(): void
    {
        $code = PrintedCodeText::parse('mhc_'.str_repeat('a', 43));

        $this->assertNotNull($code);
        $this->assertSame(hash('sha256', 'mhc_'.str_repeat('a', 43)), $code->fingerprint());
        $this->assertSame(hash('sha256', 'any scan at all'), PrintedCodeText::fingerprintOf('any scan at all'));
    }

    public function test_only_text_of_the_codes_shape_is_read_as_one(): void
    {
        foreach (['mhc_'.str_repeat('a', 42), 'mhc_'.str_repeat('a', 44), 'mhk_'.str_repeat('a', 43), 'mhc_'.str_repeat('a', 42).'-', 'mhc_'.str_repeat('a', 43)."\n", ''] as $text) {
            $this->assertNull(PrintedCodeText::parse($text), $text);
        }
    }

    public function test_a_dump_hides_the_text(): void
    {
        $code = PrintedCodeText::parse('mhc_'.str_repeat('b', 43));

        $this->assertNotNull($code);
        $this->assertStringNotContainsString(str_repeat('b', 43), print_r($code, true));
    }

    /**
     * The 32 bytes base62 digits in the public ids' alphabet write, read back by long multiplication.
     *
     * @param  string  $digits  The digits.
     */
    private static function bytesOf(string $digits): string
    {
        $bytes = array_fill(0, 32, 0);
        foreach (str_split($digits) as $digit) {
            $carry = (int) strpos(PublicId::ALPHABET, $digit);
            for ($index = 31; $index >= 0; $index--) {
                $value = $bytes[$index] * 62 + $carry;
                $bytes[$index] = $value & 0xFF;
                $carry = $value >> 8;
            }
            self::assertSame(0, $carry, 'The number fits in 32 bytes.');
        }

        return pack('C*', ...$bytes);
    }
}
