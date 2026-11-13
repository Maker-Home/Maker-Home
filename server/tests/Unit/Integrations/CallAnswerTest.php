<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\CallAnswer;
use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\ProviderNonsense;
use PHPUnit\Framework\TestCase;

/**
 * What a receiver may ask the door to answer a proven call with (docs/design.md INT-9, SEC-26): a body of
 * at most a few kilobytes, of a media type, and only on a call it proved.
 */
final class CallAnswerTest extends TestCase
{
    public function test_an_answer_up_to_the_limit_of_a_media_type_is_taken(): void
    {
        $answer = new CallAnswer(str_repeat('a', CallAnswer::MAX_BYTES), 'text/plain; charset=utf-8');

        $this->assertSame(CallAnswer::MAX_BYTES, strlen($answer->body));
        $this->assertSame($answer, CallProof::proven('record', $answer)->answer);
        $this->assertNull(CallProof::proven('record')->answer);
        $this->assertNull(CallProof::refused('Not genuine.')->answer);
    }

    public function test_an_answer_past_the_limit_is_nonsense(): void
    {
        $this->expectException(ProviderNonsense::class);

        new CallAnswer(str_repeat('a', CallAnswer::MAX_BYTES + 1), 'text/plain');
    }

    public function test_an_answer_whose_type_is_no_media_type_is_nonsense(): void
    {
        $this->expectException(ProviderNonsense::class);

        new CallAnswer('challenge', "text/plain\r\nSet-Cookie: x=1");
    }
}
