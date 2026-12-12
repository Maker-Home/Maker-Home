<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\WebhookVerificationStatus;
use App\Support\Refusal;
use Tests\Support\Integrations\RecordingMessageReplies;

/**
 * The cases a message transport that receives replies is held to (docs/design.md INT-5, EVT-46): the test of
 * every plugin that declares it uses this beside the webhook receiver's conformance suite. A reply that names
 * the message it answers is handed to the core's {@see RecordingMessageReplies} with that reference, its sender
 * and its words; one that names none is handed with no reference, for the core to answer; a message a program
 * sent is handed nothing, or handed as automatic; and a reply the core cannot take now holds its call.
 *
 * Each reply goes the way the system takes it: proven, at the door or by asking back, then kept, then
 * processed from what was kept, never from the call as it arrived.
 */
trait MessageReplyCases
{
    /**
     * The receiver, the same one for the whole of a case.
     */
    abstract protected function messageReceiver(): WebhookReceiver;

    /**
     * The core's handler of replies the receiver was given.
     */
    abstract protected function messageReplies(): RecordingMessageReplies;

    /**
     * A genuine reply, as its outside system sends it.
     *
     * @param  ?string  $answers  The outside id of the message it answers, as the transport answered it when it
     *                            took it; null for one that names none.
     * @param  string  $from  Who sent it, in the outside system's own form.
     * @param  string  $words  What they wrote.
     * @param  string  $callId  An id of the call's own.
     */
    abstract protected function messageReplyCall(?string $answers, string $from, string $words, string $callId): IncomingWebhook;

    /**
     * The same reply as a program of the outside system sends it, such as a bot or an automatic answer.
     *
     * @param  string  $answers  The outside id of the message it answers.
     * @param  string  $callId  An id of the call's own.
     */
    abstract protected function automaticReplyCall(string $answers, string $callId): IncomingWebhook;

    /**
     * The outside id of a message the transport took, as it answered it.
     */
    abstract protected function answeredMessage(): string;

    /**
     * The sender a reply comes from, in the outside system's own form.
     */
    abstract protected function replySender(): string;

    public function test_a_reply_that_names_its_message_is_handed_to_the_core_with_its_reference_its_sender_and_its_words(): void
    {
        $processed = $this->messageReplyTaken($this->messageReplyCall($this->answeredMessage(), $this->replySender(), 'Yes, bring your own glasses.', 'message-reply-1'));

        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertCount(1, $this->messageReplies()->received);
        $reply = $this->messageReplies()->received[0];
        $this->assertSame([$this->answeredMessage(), $this->replySender(), 'Yes, bring your own glasses.', false], [$reply->reference, $reply->from, $reply->text, $reply->automatic]);
    }

    public function test_a_reply_that_names_no_message_is_handed_with_no_reference(): void
    {
        $processed = $this->messageReplyTaken($this->messageReplyCall(null, $this->replySender(), 'Is this the right place to ask?', 'message-reply-2'));

        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertCount(1, $this->messageReplies()->received);
        $this->assertNull($this->messageReplies()->received[0]->reference, 'The core answers a reply that names nothing.');
    }

    public function test_a_reply_a_program_sent_is_never_handed_as_a_person_s(): void
    {
        $processed = $this->messageReplyTaken($this->automaticReplyCall($this->answeredMessage(), 'message-reply-3'));

        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertSame([], array_values(array_filter($this->messageReplies()->received, static fn (object $reply): bool => ! $reply->automatic)), 'Nothing a program sent is handed in as a person\'s reply.');
    }

    public function test_a_reply_the_core_cannot_take_now_holds_its_call(): void
    {
        $this->messageReplies()->result = new Refusal(RefusalCode::Unavailable, 'Not now.', 'The core cannot take it now.');

        $processed = $this->messageReplyTaken($this->messageReplyCall($this->answeredMessage(), $this->replySender(), 'See you there.', 'message-reply-4'));

        $this->assertInstanceOf(Refusal::class, $processed, 'A reply the core cannot take is answered as a refusal, so its call holds its record until it is replayed.');
    }

    /**
     * A reply as the system takes it: proven, at the door or by asking back, then kept, then processed
     * from what was kept.
     *
     * @param  IncomingWebhook  $call  The reply as it arrives.
     */
    private function messageReplyTaken(IncomingWebhook $call): WebhookResult|Refusal
    {
        $receiver = $this->messageReceiver();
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
