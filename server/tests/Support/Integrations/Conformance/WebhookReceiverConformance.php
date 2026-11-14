<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Enums\Integrations\CallProofVerdict;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * The conformance suite of the `webhookReceiver` contract (docs/design.md INT-5, INT-9, SEC-26): a
 * receiver's own test extends it. A genuine call is proven and names its record, and a call sent again is
 * named by the same sender's id where the receiver reads one; a forged one, a genuine
 * one replayed long after it was signed and a genuine one whose body was changed are each refused with a
 * reason, never thrown at; a receiver that says it reads its sender's id names every call, and one that
 * does not names none; processing a call twice has no further effect; and a receiver that asks back is
 * asked back for an unsigned call, proves the genuine one and refuses one its sender does not confirm.
 */
abstract class WebhookReceiverConformance extends TestCase
{
    /**
     * A receiver to try.
     */
    abstract protected function receiver(): WebhookReceiver;

    /**
     * A genuine call about a record, as its outside system sends it at a moment.
     *
     * @param  string  $record  The record's key.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    abstract protected function genuineCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall;

    /**
     * The same call with its proof made by someone without the secret.
     *
     * @param  string  $record  The record's key.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    abstract protected function forgedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall;

    /**
     * A genuine call whose proof was made long before it arrives: one captured and sent again later.
     *
     * @param  string  $record  The record's key.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    abstract protected function staleCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall;

    /**
     * A genuine call whose body was changed after its proof was made.
     *
     * @param  string  $record  The record's key.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    abstract protected function tamperedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall;

    /**
     * A call that carries no proof and that its sender, asked back, does not confirm; null for a receiver
     * that does not ask back.
     *
     * @param  string  $record  The record's key.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    abstract protected function unconfirmedCall(string $record, string $callId, \DateTimeImmutable $at): ?IncomingCall;

    /**
     * A call that carries no proof, as a sender that is proven by asking it back sends it; null for a
     * receiver that does not ask back.
     *
     * @param  string  $record  The record's key.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    abstract protected function unsignedCall(string $record, string $callId, \DateTimeImmutable $at): ?IncomingCall;

    /**
     * Whether the receiver reads its sender's own id for a call, so a call sent again is known (R205).
     */
    abstract protected function namesItsCalls(): bool;

    /**
     * What processing has done so far, as something to compare: its effect on the core's services.
     */
    abstract protected function effects(WebhookReceiver $receiver): string;

    public function test_a_genuine_call_is_proven_and_names_its_record(): void
    {
        $proof = $this->receiver()->prove($this->genuineCall('record-1', 'call-1', new \DateTimeImmutable('@1800000000')));

        $this->assertNotInstanceOf(Refusal::class, $proof);
        $this->assertSame(CallProofVerdict::Proven, $proof->verdict);
        $this->assertSame('record-1', $proof->recordKey);
        $this->assertNull($proof->answer, 'An ordinary call is answered with no body.');
    }

    public function test_a_call_its_sender_sends_again_is_named_by_the_same_sender_s_id_and_another_call_by_another(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $receiver = $this->receiver();

        $first = $receiver->prove($this->genuineCall('record-1', 'call-1', $at));
        $again = $receiver->prove($this->genuineCall('record-1', 'call-1', $at->modify('+30 seconds')));
        $another = $receiver->prove($this->genuineCall('record-1', 'call-2', $at));

        $this->assertInstanceOf(CallProof::class, $first);
        $this->assertInstanceOf(CallProof::class, $again);
        $this->assertInstanceOf(CallProof::class, $another);
        foreach ([$first, $again, $another] as $proof) {
            $this->assertSame(CallProofVerdict::Proven, $proof->verdict);
        }
        if (! $this->namesItsCalls()) {
            $this->assertSame([null, null, null], [$first->senderCallId, $again->senderCallId, $another->senderCallId], 'A receiver that reads no sender\'s id names no call.');

            return;
        }
        $this->assertNotNull($first->senderCallId, 'A receiver that reads its sender\'s id names each call.');
        $this->assertSame($first->senderCallId, $again->senderCallId, 'The same call is named the same each time it is sent.');
        $this->assertNotNull($another->senderCallId);
        $this->assertNotSame($first->senderCallId, $another->senderCallId, 'Another call is named another.');
    }

    public function test_a_forged_call_is_refused_with_a_reason(): void
    {
        $proof = $this->receiver()->prove($this->forgedCall('record-1', 'call-2', new \DateTimeImmutable('@1800000000')));

        $this->assertNotInstanceOf(Refusal::class, $proof);
        $this->assertSame(CallProofVerdict::Refused, $proof->verdict);
        $this->assertNotSame('', (string) $proof->reason);
        $this->assertNull($proof->answer, 'A call not proven is given no answer of the provider\'s.');
    }

    public function test_a_genuine_call_signed_long_before_it_arrives_is_refused_with_a_reason(): void
    {
        $proof = $this->receiver()->prove($this->staleCall('record-1', 'call-5', new \DateTimeImmutable('@1800000000')));

        $this->assertNotInstanceOf(Refusal::class, $proof);
        $this->assertSame(CallProofVerdict::Refused, $proof->verdict);
        $this->assertNotSame('', (string) $proof->reason);
    }

    public function test_a_genuine_call_whose_body_was_changed_is_refused_with_a_reason(): void
    {
        $proof = $this->receiver()->prove($this->tamperedCall('record-1', 'call-6', new \DateTimeImmutable('@1800000000')));

        $this->assertNotInstanceOf(Refusal::class, $proof);
        $this->assertSame(CallProofVerdict::Refused, $proof->verdict);
        $this->assertNotSame('', (string) $proof->reason);
    }

    public function test_processing_a_call_twice_has_no_further_effect(): void
    {
        $receiver = $this->receiver();
        $call = $this->genuineCall('record-2', 'call-3', new \DateTimeImmutable('@1800000000'));
        $stored = new IncomingCall($call->body, $call->contentType, [], $call->receivedAt);

        $first = $receiver->process($stored);
        $once = $this->effects($receiver);
        $second = $receiver->process($stored);

        $this->assertInstanceOf(ProcessedCall::class, $first);
        $this->assertInstanceOf(ProcessedCall::class, $second);
        $this->assertSame($once, $this->effects($receiver));
    }

    public function test_a_receiver_that_asks_back_asks_for_an_unsigned_call_and_proves_the_genuine_one(): void
    {
        $call = $this->unsignedCall('record-3', 'call-4', new \DateTimeImmutable('@1800000000'));
        if ($call === null) {
            $this->addToAssertionCount(1);

            return;
        }
        $receiver = $this->receiver();

        $atDoor = $receiver->prove($call);
        $askedBack = $receiver->askBack(new IncomingCall($call->body, $call->contentType, [], $call->receivedAt));

        $this->assertNotInstanceOf(Refusal::class, $atDoor);
        $this->assertSame([CallProofVerdict::AskBack, 'record-3'], [$atDoor->verdict, $atDoor->recordKey]);
        $this->assertNotInstanceOf(Refusal::class, $askedBack);
        $this->assertSame(CallProofVerdict::Proven, $askedBack->verdict);
    }

    public function test_a_receiver_that_asks_back_refuses_a_call_its_sender_does_not_confirm(): void
    {
        $call = $this->unconfirmedCall('record-4', 'call-7', new \DateTimeImmutable('@1800000000'));
        if ($call === null) {
            $this->addToAssertionCount(1);

            return;
        }

        $askedBack = $this->receiver()->askBack(new IncomingCall($call->body, $call->contentType, [], $call->receivedAt));

        $this->assertNotInstanceOf(Refusal::class, $askedBack);
        $this->assertSame(CallProofVerdict::Refused, $askedBack->verdict);
        $this->assertNotSame('', (string) $askedBack->reason);
    }
}
