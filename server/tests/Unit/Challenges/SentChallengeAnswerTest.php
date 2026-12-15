<?php

declare(strict_types=1);

namespace Tests\Unit\Challenges;

use App\Support\Challenges\SentChallengeAnswer;
use PHPUnit\Framework\TestCase;

/**
 * The answer to a challenge (docs/design.md SEC-15): the id the server gives holds no full stop
 * whatever the plugin's own id holds, an answer splits at its first full stop, and text that is not an id
 * the server could have given is no answer.
 */
final class SentChallengeAnswerTest extends TestCase
{
    public function test_any_plugin_id_comes_back_whole_with_the_response_that_follows_it(): void
    {
        foreach (['challenge-1', 'a.b.c', "\0\xff+/=", str_repeat('x', 300)] as $pluginId) {
            $id = SentChallengeAnswer::idFor($pluginId);
            $this->assertStringNotContainsString('.', $id);
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $id);

            $read = SentChallengeAnswer::read($id.'.token.with.stops');
            $this->assertNotNull($read);
            $this->assertSame($pluginId, $read->challengeId);
            $this->assertSame('token.with.stops', $read->response);
        }
    }

    public function test_text_that_is_not_an_id_a_stop_and_a_response_is_no_answer(): void
    {
        foreach (['', 'no-stop', '.response', 'Zm9v.', '!!.response', 'Zm9v=.response', 'Zm9.response'] as $text) {
            $this->assertNull(SentChallengeAnswer::read($text), $text);
        }
    }
}
