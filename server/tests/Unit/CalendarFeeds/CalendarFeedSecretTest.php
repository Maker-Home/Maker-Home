<?php

declare(strict_types=1);

namespace Tests\Unit\CalendarFeeds;

use App\Support\CalendarFeeds\CalendarFeedSecret;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedRandomSource;

/**
 * The secret of a private calendar feed's address (docs/design.md API-23, LOG-3): `mhf_` and 43 characters
 * of the public ids' alphabet, written from exactly 32 random bytes with every bit kept; its fingerprint
 * is the SHA-256 of the whole text; and a dump never shows it.
 */
final class CalendarFeedSecretTest extends TestCase
{
    public function test_a_secret_is_mhf_and_43_letters_and_digits_from_32_random_bytes(): void
    {
        $texts = [];
        foreach ([str_repeat("\xff", 32), str_repeat("\x00", 32), str_repeat("\x00", 31)."\x01"] as $bytes) {
            $random = new FixedRandomSource;
            $random->queue($bytes);
            $texts[] = CalendarFeedSecret::made($random)->text();
        }

        foreach ($texts as $text) {
            $this->assertMatchesRegularExpression('/^mhf_[0-9A-Za-z]{43}$/', $text);
        }
        $this->assertSame('mhf_'.str_repeat('0', 43), $texts[1]);
        $this->assertSame('mhf_'.str_repeat('0', 42).'1', $texts[2]);
        $this->assertCount(3, array_unique($texts));
    }

    public function test_its_fingerprint_is_the_sha_256_of_the_whole_text_and_a_dump_hides_it(): void
    {
        $random = new FixedRandomSource;
        $random->queue(str_repeat("\x07", 32));
        $secret = CalendarFeedSecret::made($random);

        $this->assertSame(hash('sha256', $secret->text()), $secret->fingerprint());
        $this->assertSame(hash('sha256', 'any text at all'), CalendarFeedSecret::fingerprintOf('any text at all'));
        $this->assertStringNotContainsString(substr($secret->text(), 4), print_r($secret, true));
    }
}
