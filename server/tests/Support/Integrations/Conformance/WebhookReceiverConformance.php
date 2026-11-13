<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Enums\Integrations\CallProofVerdict;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * The conformance suite of the `webhookReceiver` contract (docs/design.md INT-5, INT-9, SEC-26): a
 * receiver's own test extends it. A genuine call is proven and names its record; a forged one is refused,
 * never thrown at; processing a call twice has no further effect; and a receiver that asks back is asked
 * back for an unsigned call, and proves the genuine one.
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
     * A call that carries no proof, as a sender that is proven by asking it back sends it; null for a
     * receiver that does not ask back.
     *
     * @param  string  $record  The record's key.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    abstract protected function unsignedCall(string $record, string $callId, \DateTimeImmutable $at): ?IncomingCall;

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
    }

    public function test_a_forged_call_is_refused_with_a_reason(): void
    {
        $proof = $this->receiver()->prove($this->forgedCall('record-1', 'call-2', new \DateTimeImmutable('@1800000000')));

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
}
