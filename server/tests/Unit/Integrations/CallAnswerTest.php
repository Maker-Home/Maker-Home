<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\CallAnswer;
use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\ProviderNonsense;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a receiver may ask the door to answer a proven call with (docs/design.md INT-9, SEC-26, R103): 1
 * to 512 printable ASCII characters, sent as plain text, and only on a call it proved.
 */
final class CallAnswerTest extends TestCase
{
    public function test_a_text_up_to_the_limit_is_taken_as_plain_text_on_a_proven_call(): void
    {
        $text = str_repeat('a', CallAnswer::MAX_LENGTH);

        $answer = CallProof::proven('record', $text)->answer;

        $this->assertInstanceOf(CallAnswer::class, $answer);
        $this->assertSame([$text, 'text/plain; charset=utf-8'], [$answer->body, $answer->contentType]);
        $this->assertNull(CallProof::proven('record')->answer);
        $this->assertNull(CallProof::refused('Not genuine.')->answer);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notPlainText(): array
    {
        return [
            'empty' => [''],
            'past the limit' => [str_repeat('a', CallAnswer::MAX_LENGTH + 1)],
            'a line break' => ["challenge\r\nSet-Cookie: x=1"],
            'a trailing line break' => ["challenge\n"],
            'not ASCII' => ["d\u{e9}fi"],
        ];
    }

    #[DataProvider('notPlainText')]
    public function test_a_text_that_is_not_short_plain_ascii_is_nonsense(string $text): void
    {
        $this->expectException(ProviderNonsense::class);

        CallProof::proven('record', $text);
    }
}
