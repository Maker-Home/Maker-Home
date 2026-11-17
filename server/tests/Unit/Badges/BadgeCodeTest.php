<?php

declare(strict_types=1);

namespace Tests\Unit\Badges;

use App\Support\Badges\BadgeCode;
use PHPUnit\Framework\TestCase;

/**
 * The text of a badge's code (docs/design.md ACC-5): a code a phone makes is 168 characters and is read
 * back whole; a text of any other shape is no code; and the moment's window runs from 15 seconds before
 * the server's clock to 5 after it, both ends included.
 */
final class BadgeCodeTest extends TestCase
{
    private const string PERSON = '0123456789ABCDEFGHIJab';

    private const string ENROLLMENT = 'abcdefghijKLMNOPQRST01';

    public function test_a_code_a_phone_makes_is_168_characters_and_is_read_back_whole(): void
    {
        $text = BadgeCode::textOf(BadgeCode::payloadOf(self::PERSON, self::ENROLLMENT, 1_700_000_000), str_repeat("\x07", 64));

        $code = BadgeCode::parse($text);

        $this->assertSame(168, strlen($text));
        $this->assertMatchesRegularExpression('/^mb\.v1\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $text);
        $this->assertInstanceOf(BadgeCode::class, $code);
        $this->assertSame([self::PERSON, self::ENROLLMENT, 1_700_000_000, str_repeat("\x07", 64)], [$code->personId, $code->enrollmentId, $code->issuedAt, $code->signature]);
    }

    public function test_a_text_of_any_other_shape_is_no_code(): void
    {
        $payload = BadgeCode::payloadOf(self::PERSON, self::ENROLLMENT, 1_700_000_000);
        $good = BadgeCode::textOf($payload, str_repeat("\x07", 64));
        $texts = [
            'mhc_SampleTextOfAPrintedCodeFortyThreeChars0',
            'mb.v2.'.substr($good, 6),
            $good.'.extra',
            substr($good, 0, -1),
            $good.'A',
            BadgeCode::textOf($payload, str_repeat("\x07", 63)),
            BadgeCode::textOf(self::PERSON.'|'.self::ENROLLMENT, str_repeat("\x07", 64)),
            BadgeCode::textOf(BadgeCode::payloadOf(self::PERSON, self::ENROLLMENT, 0), str_repeat("\x07", 64)),
            BadgeCode::textOf(self::PERSON.'|'.self::ENROLLMENT.'|-5', str_repeat("\x07", 64)),
            BadgeCode::textOf(BadgeCode::payloadOf('short', self::ENROLLMENT, 1_700_000_000), str_repeat("\x07", 64)),
            substr_replace($good, '+', 10, 1),
            'mb.v1.'.str_repeat('A', 300),
        ];

        foreach ($texts as $index => $text) {
            $this->assertNull(BadgeCode::parse($text), "Text {$index} is no code.");
        }
    }

    public function test_the_window_runs_from_fifteen_seconds_before_to_five_after_both_ends_included(): void
    {
        $code = BadgeCode::parse(BadgeCode::textOf(BadgeCode::payloadOf(self::PERSON, self::ENROLLMENT, 1_700_000_000), str_repeat("\x07", 64)));
        $this->assertInstanceOf(BadgeCode::class, $code);
        $at = static fn (string $seconds): \DateTimeImmutable => \DateTimeImmutable::createFromFormat('U.u', $seconds) ?: throw new \LogicException('A moment.');

        $this->assertTrue($code->isFreshAt($at('1700000015.000000')));
        $this->assertFalse($code->isFreshAt($at('1700000015.000001')));
        $this->assertTrue($code->isFreshAt($at('1700000013.000000')), 'A code that reached the server 13 seconds after it was made is accepted.');
        $this->assertFalse($code->isFreshAt($at('1700000016.000000')));
        $this->assertTrue($code->isFreshAt($at('1699999995.000000')));
        $this->assertFalse($code->isFreshAt($at('1699999994.999999')));
    }
}
