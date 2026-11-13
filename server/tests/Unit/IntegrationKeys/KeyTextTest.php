<?php

declare(strict_types=1);

namespace Tests\Unit\IntegrationKeys;

use App\Support\IntegrationKeys\KeyText;
use PHPUnit\Framework\TestCase;

/**
 * The text of an integration key (docs/design.md API-22): `mhk_<short id>_<secret>`, read back exactly,
 * its secret compared with the stored hash in constant time, and never shown in a dump.
 */
final class KeyTextTest extends TestCase
{
    private const string SHORT = 'Ab3dEf6hIj9K';

    private const string SECRET = 'q8W2e4R6t0Y1u3I5o7P9a2S4d6F8g0H1';

    public function test_a_key_is_written_and_read_back_exactly(): void
    {
        $text = new KeyText(self::SHORT, self::SECRET);

        $this->assertSame('mhk_'.self::SHORT.'_'.self::SECRET, $text->text());
        $read = KeyText::parse($text->text());
        $this->assertInstanceOf(KeyText::class, $read);
        $this->assertSame([self::SHORT, self::SECRET], [$read->shortId, $read->secret]);
    }

    public function test_text_that_is_not_a_keys_shape_is_no_key(): void
    {
        foreach ([
            '',
            'mhk_'.self::SHORT.'_'.self::SECRET.' ',
            'mhk_'.self::SHORT.'_'.self::SECRET."\n",
            'MHK_'.self::SHORT.'_'.self::SECRET,
            'mhk_'.self::SHORT.'_'.substr(self::SECRET, 1),
            'mhk_'.substr(self::SHORT, 1).'_'.self::SECRET,
            'mhk_'.self::SHORT.'-'.self::SECRET,
            'mhk_'.self::SHORT.'_'.substr(self::SECRET, 1).'_',
            'Bearer mhk_'.self::SHORT.'_'.self::SECRET,
        ] as $notAKey) {
            $this->assertNull(KeyText::parse($notAKey), var_export($notAKey, true));
        }
    }

    public function test_the_secret_matches_its_sha256_hash_and_no_other(): void
    {
        $text = new KeyText(self::SHORT, self::SECRET);

        $this->assertSame(hash('sha256', self::SECRET), $text->secretHash());
        $this->assertTrue($text->matches(hash('sha256', self::SECRET)));
        $this->assertFalse($text->matches(hash('sha256', strrev(self::SECRET))));
        $this->assertFalse($text->matches(hash('sha256', self::SHORT.'_'.self::SECRET)), 'The hash is of the secret alone.');
    }

    public function test_a_dump_never_shows_the_secret(): void
    {
        $dumped = print_r(new KeyText(self::SHORT, self::SECRET), true);

        $this->assertStringNotContainsString(self::SECRET, $dumped);
        $this->assertStringContainsString(self::SHORT, $dumped);
    }
}
