<?php

declare(strict_types=1);

namespace Tests\Unit\Registrations;

use App\Support\Registrations\SessionPassText;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedRandomSource;

/**
 * The text of a session pass (docs/design.md EVT-33, SEC-36, LOG-3): `mhp_` and 43 characters of the public
 * ids' alphabet from exactly 32 random bytes, every bit kept, the largest number written as every pass on
 * file was; its fingerprint is the SHA-256 of the whole
 * text; any other shape is no pass; and a dump never shows it.
 */
final class SessionPassTextTest extends TestCase
{
    public function test_a_pass_is_mhp_and_43_letters_and_digits_from_32_random_bytes(): void
    {
        $texts = [];
        foreach ([str_repeat("\x00", 32), str_repeat("\x00", 31)."\x01", "\x80".str_repeat("\x00", 31)] as $bytes) {
            $random = new FixedRandomSource;
            $random->queue($bytes);
            $texts[] = SessionPassText::made($random)->text();
        }

        $this->assertSame('mhp_'.str_repeat('0', 43), $texts[0]);
        foreach ($texts as $text) {
            $this->assertSame(47, strlen($text));
            $this->assertMatchesRegularExpression('/^mhp_[0-9A-Za-z]{43}$/', $text);
        }
        $this->assertCount(3, array_unique($texts), 'Different bytes are different passes.');
    }

    public function test_the_largest_256_bit_number_is_written_whole_as_every_pass_on_file_was(): void
    {
        $random = new FixedRandomSource;
        $random->queue(str_repeat("\xff", 32));

        $pass = SessionPassText::made($random);

        $this->assertSame('mhp_yhjskwdA6OZ1AL1YmHWZWm8LLG7HjnuCA2j5rOw8Xp1', $pass->text());
        $this->assertSame(hash('sha256', 'mhp_yhjskwdA6OZ1AL1YmHWZWm8LLG7HjnuCA2j5rOw8Xp1'), $pass->fingerprint(), 'A pass on file is still found by its fingerprint.');
    }

    public function test_its_fingerprint_is_the_sha_256_of_the_whole_text(): void
    {
        $pass = SessionPassText::parse('mhp_'.str_repeat('b', 43));

        $this->assertNotNull($pass);
        $this->assertSame(hash('sha256', 'mhp_'.str_repeat('b', 43)), $pass->fingerprint());
    }

    public function test_only_text_of_the_passes_shape_is_read_as_one(): void
    {
        foreach (['mhp_'.str_repeat('a', 42), 'mhp_'.str_repeat('a', 44), 'mhk_'.str_repeat('a', 43), 'mhp_'.str_repeat('a', 42).'-', 'mhp_'.str_repeat('a', 43)."\n", ''] as $text) {
            $this->assertNull(SessionPassText::parse($text), $text);
        }
        $this->assertNotNull(SessionPassText::parse('mhp_'.str_repeat('Z', 43)));
    }

    public function test_a_dump_never_shows_the_text(): void
    {
        $pass = SessionPassText::parse('mhp_'.str_repeat('c', 43));
        $this->assertNotNull($pass);

        $this->assertStringNotContainsString(str_repeat('c', 43), print_r($pass, true));
        $this->assertStringContainsString('(hidden)', print_r($pass, true));
    }
}
