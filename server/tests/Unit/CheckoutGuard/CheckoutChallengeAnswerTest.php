<?php

declare(strict_types=1);

namespace Tests\Unit\CheckoutGuard;

use App\Support\CheckoutGuard\CheckoutChallengeAnswer;
use PHPUnit\Framework\TestCase;

/**
 * The answer to a checkout's challenge (docs/design.md SEC-15): the id the guard gives holds no full stop
 * whatever the plugin's own id holds, an answer splits at its first full stop, and text that is not an id
 * the guard could have given is no answer.
 */
final class CheckoutChallengeAnswerTest extends TestCase
{
    public function test_any_plugin_id_comes_back_whole_with_the_response_that_follows_it(): void
    {
        foreach (['challenge-1', 'a.b.c', "\0\xff+/=", str_repeat('x', 300)] as $pluginId) {
            $id = CheckoutChallengeAnswer::idFor($pluginId);
            $this->assertStringNotContainsString('.', $id);
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $id);

            $read = CheckoutChallengeAnswer::read($id.'.token.with.stops');
            $this->assertNotNull($read);
            $this->assertSame($pluginId, $read->challengeId);
            $this->assertSame('token.with.stops', $read->response);
        }
    }

    public function test_text_that_is_not_an_id_a_stop_and_a_response_is_no_answer(): void
    {
        foreach (['', 'no-stop', '.response', 'Zm9v.', '!!.response', 'Zm9v=.response', 'Zm9.response'] as $text) {
            $this->assertNull(CheckoutChallengeAnswer::read($text), $text);
        }
    }
}
