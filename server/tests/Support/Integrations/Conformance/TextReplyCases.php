<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Integrations\WebhookVerificationStatus;
use App\Support\Refusal;
use Tests\Support\Integrations\RecordingTextReplies;

/**
 * The cases a text transport's receiver is held to for the replies people send to its texts (docs/design.md
 * MSG-9, LOG-3): the test of every plugin that carries texts uses this beside the webhook receiver's
 * conformance suite. A reply of stop is handed to the core's {@see RecordingTextReplies} as a stop at the
 * number it came from, and a request for help as help; any other reply, a longer one that holds the word
 * stop among them, is handed nothing; what is kept of a reply that is neither holds neither its words nor
 * its number; a reply the core cannot take now holds its call; and a stop worked twice has no further
 * effect at the core.
 *
 * Each reply goes the way the system takes it: proven, at the door or by asking back, then kept, then
 * processed from what was kept, never from the call as it arrived.
 */
trait TextReplyCases
{
    /**
     * The receiver, the same one for the whole of a case.
     */
    abstract protected function textReceiver(): WebhookReceiver;

    /**
     * The core's taker of replies the receiver was given.
     */
    abstract protected function textReplies(): RecordingTextReplies;

    /**
     * A genuine reply, as its outside system sends it.
     *
     * @param  string  $from  The number it came from, in the outside system's own form.
     * @param  string  $words  What the person wrote.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    abstract protected function replyCall(string $from, string $words, string $callId, \DateTimeImmutable $at): IncomingWebhook;

    public function test_a_reply_of_stop_is_handed_to_the_core_as_a_stop_at_the_number_it_came_from(): void
    {
        $processed = $this->replyTaken($this->replyCall('+15550104478', 'STOP', 'reply-1', new \DateTimeImmutable('@1800000000')));

        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertSame(['+15550104478'], $this->textReplies()->stopped, 'A stop is handed to the core with the number it came from.');
        $this->assertSame([], $this->textReplies()->helped);
    }

    public function test_a_reply_that_asks_for_help_is_handed_to_the_core_as_help_and_stops_nothing(): void
    {
        $processed = $this->replyTaken($this->replyCall('+15550104478', 'HELP', 'reply-2', new \DateTimeImmutable('@1800000000')));

        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertSame(['+15550104478'], $this->textReplies()->helped);
        $this->assertSame([], $this->textReplies()->stopped, 'Help stops nothing.');
    }

    public function test_a_reply_that_is_neither_is_handed_nothing_though_it_holds_the_word_stop(): void
    {
        foreach (['Thanks, see you at the open night', 'stop please', 'please help me'] as $at => $words) {
            $processed = $this->replyTaken($this->replyCall('+15550104478', $words, 'reply-3-'.$at, new \DateTimeImmutable('@1800000000')));

            $this->assertInstanceOf(WebhookResult::class, $processed);
        }
        $this->assertSame([[], []], [$this->textReplies()->stopped, $this->textReplies()->helped], 'Only a reply that is the one word is a stop or a request for help.');
    }

    public function test_what_is_kept_of_a_reply_that_is_neither_holds_neither_its_words_nor_its_number(): void
    {
        $call = $this->replyCall('+15550104478', 'Meet me at the north door', 'reply-4', new \DateTimeImmutable('@1800000000'));

        $kept = $this->textReceiver()->redact($call);

        $this->assertIsString($kept);
        foreach (['Meet me at the north door', 'Meet', 'north', '15550104478'] as $text) {
            $this->assertStringContainsString($text, urldecode($call->body), 'The call carries the text.');
            $this->assertStringNotContainsString($text, urldecode($kept), 'What is kept of a reply holds none of its words and, for one that is neither stop nor help, not its number.');
        }
    }

    public function test_a_reply_the_core_cannot_take_now_holds_its_call(): void
    {
        $this->textReplies()->refusing = true;

        $processed = $this->replyTaken($this->replyCall('+15550104478', 'STOP', 'reply-5', new \DateTimeImmutable('@1800000000')));

        $this->assertInstanceOf(Refusal::class, $processed, 'A stop the core cannot take is answered as a refusal, so its call holds its record until it is replayed.');
    }

    public function test_a_stop_worked_twice_has_no_further_effect_at_the_core(): void
    {
        $call = $this->replyCall('+15550104478', 'STOP', 'reply-6', new \DateTimeImmutable('@1800000000'));

        $this->replyTaken($call);
        $once = $this->textReplies()->effects();
        $this->replyTaken($call);

        $this->assertSame($once, $this->textReplies()->effects());
    }

    /**
     * A reply as the system takes it: proven, at the door or by asking back, then kept, then processed
     * from what was kept.
     *
     * @param  IncomingWebhook  $call  The reply as it arrives.
     */
    private function replyTaken(IncomingWebhook $call): WebhookResult|Refusal
    {
        $receiver = $this->textReceiver();
        $proof = $receiver->verify($call);
        $this->assertInstanceOf(WebhookVerification::class, $proof, 'A genuine reply is proven.');
        $kept = $receiver->redact($call);
        $this->assertIsString($kept);
        $stored = new IncomingWebhook($kept, $call->contentType, [], $call->receivedAt, 'StoredReplyRow0000000001');
        if ($proof->status === WebhookVerificationStatus::VerifyWithSender) {
            $proof = $receiver->verifyWithSender($stored);
            $this->assertInstanceOf(WebhookVerification::class, $proof);
        }
        $this->assertSame(WebhookVerificationStatus::Verified, $proof->status, 'A genuine reply is proven.');

        return $receiver->handle($stored);
    }
}
