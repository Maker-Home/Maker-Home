<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Enums\Integrations\CallProofVerdict;
use PHPUnit\Framework\TestCase;

/**
 * The conformance suite of the `webhookReceiver` contract (docs/design.md INT-5, INT-9, SEC-26): a
 * receiver's own test extends it. A genuine call is proven and names its record, and a call sent again is
 * named by the same sender's id where the receiver reads one; a forged one, a genuine
 * one replayed long after it was signed and a genuine one whose body was changed are each refused with a
 * reason, never thrown at; a receiver that says it reads its sender's id names every call, and one that
 * does not names none; processing a call twice has no further effect; and a receiver that asks back is
 * asked back for an unsigned call, proves the genuine one and refuses one its sender does not confirm.
 *
 * The subclass says how its receiver proves a genuine call ({@see provesByAskingBack()}), and every case
 * runs as the system runs it. A receiver that proves at the door answers proven or refused there, and
 * never ask back for a call its sender signed. A receiver that proves by asking back, because its sender
 * signs nothing, answers ask back at the door for every call, naming the record the call says it is
 * about, and then answers from {@see WebhookReceiver::askBack()}, given the call as it was stored: proven
 * for the genuine call, naming the same record, and refused with a reason for the forged one, the one its
 * sender does not know and the one whose body was changed since.
 *
 * There is no age rule on the asking-back path, and the suite holds a receiver to that: a genuine call
 * asked back long after its event was made is still proven. A sender that signs nothing sends the same
 * event again, for days, until it is answered, and the event's own time is when the event was made, not
 * when this attempt was sent. Judging its age by that time would refuse the sender's own late retries
 * and lose what they report. What stops a replay on this path is the sender's id: a second arrival of the
 * same event is the same call, which the system takes once. At the door the age rule stands: a signed
 * call is signed when it is sent, so one signed long before it arrived is a replay and is refused.
 *
 * On both paths a call sent again is named by the same sender's id. A receiver that proves its signed calls at the door and asks back for
 * calls of another kind, as one with an older unsigned kind of notice does, says it proves at the door,
 * and the cases of unsigned calls hold its other kind to the same two steps.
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
     * A genuine call whose proof was made long before it arrives: one captured and sent again later. For a
     * receiver that proves by asking back, a call its sender confirms, about an event made long before
     * the call arrives, as the sender's own late retry is.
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
     * How the receiver proves a genuine call: false at the door, by its signature; true by asking its
     * sender back, for a sender that signs nothing, so the door answers ask back for every call.
     */
    abstract protected function provesByAskingBack(): bool;

    /**
     * What processing has done so far, as something to compare: its effect on the core's services.
     */
    abstract protected function effects(WebhookReceiver $receiver): string;

    public function test_a_genuine_call_is_proven_and_names_its_record(): void
    {
        $proof = $this->proofOf($this->receiver(), $this->genuineCall('record-1', 'call-1', new \DateTimeImmutable('@1800000000')), 'record-1');

        $this->assertSame(CallProofVerdict::Proven, $proof->verdict);
        $this->assertSame('record-1', $proof->recordKey);
        $this->assertNull($proof->answer, 'An ordinary call is answered with no body.');
    }

    public function test_a_call_its_sender_sends_again_is_named_by_the_same_sender_s_id_and_another_call_by_another(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $receiver = $this->receiver();

        $first = $this->proofOf($receiver, $this->genuineCall('record-1', 'call-1', $at), 'record-1');
        $again = $this->proofOf($receiver, $this->genuineCall('record-1', 'call-1', $at->modify('+30 seconds')), 'record-1');
        $another = $this->proofOf($receiver, $this->genuineCall('record-1', 'call-2', $at), 'record-1');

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
        $proof = $this->proofOf($this->receiver(), $this->forgedCall('record-1', 'call-2', new \DateTimeImmutable('@1800000000')));

        $this->assertSame(CallProofVerdict::Refused, $proof->verdict);
        $this->assertNotSame('', (string) $proof->reason);
        $this->assertNull($proof->answer, 'A call not proven is given no answer of the provider\'s.');
    }

    public function test_a_genuine_call_signed_long_before_it_arrives_is_refused_with_a_reason(): void
    {
        if ($this->provesByAskingBack()) {
            $this->addToAssertionCount(1);

            return;
        }
        $proof = $this->proofOf($this->receiver(), $this->staleCall('record-1', 'call-5', new \DateTimeImmutable('@1800000000')));

        $this->assertSame(CallProofVerdict::Refused, $proof->verdict);
        $this->assertNotSame('', (string) $proof->reason);
    }

    public function test_a_genuine_call_asked_back_long_after_its_event_was_made_is_still_proven(): void
    {
        if (! $this->provesByAskingBack()) {
            $this->addToAssertionCount(1);

            return;
        }

        $proof = $this->proofOf($this->receiver(), $this->staleCall('record-1', 'call-5', new \DateTimeImmutable('@1800000000')), 'record-1');

        $this->assertSame([CallProofVerdict::Proven, 'record-1'], [$proof->verdict, $proof->recordKey], 'Asking back has no age rule: a sender that signs nothing retries for days, and a repeat is stopped by its sender\'s id, not by its age.');
    }

    public function test_a_genuine_call_whose_body_was_changed_is_refused_with_a_reason(): void
    {
        $proof = $this->proofOf($this->receiver(), $this->tamperedCall('record-1', 'call-6', new \DateTimeImmutable('@1800000000')));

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
            $this->assertFalse($this->provesByAskingBack(), 'A receiver that proves by asking back says what an unsigned call is.');

            return;
        }

        $askedBack = $this->askedBack($this->receiver(), $call, 'record-3');

        $this->assertSame([CallProofVerdict::Proven, 'record-3'], [$askedBack->verdict, $askedBack->recordKey]);
    }

    public function test_a_receiver_that_asks_back_refuses_a_call_its_sender_does_not_confirm(): void
    {
        $call = $this->unconfirmedCall('record-4', 'call-7', new \DateTimeImmutable('@1800000000'));
        if ($call === null) {
            $this->assertFalse($this->provesByAskingBack(), 'A receiver that proves by asking back says what a call its sender does not confirm is.');

            return;
        }

        $askedBack = $this->askedBack($this->receiver(), $call);

        $this->assertSame(CallProofVerdict::Refused, $askedBack->verdict);
        $this->assertNotSame('', (string) $askedBack->reason);
        $this->assertNull($askedBack->answer, 'A call not proven is given no answer of the provider\'s.');
    }

    /**
     * What the system finds of a call, by the path the subclass names: the door's answer for a receiver
     * that proves at the door, which is then never ask back; for one that proves by asking back, the
     * answer of asking back for the call the door stored to be asked about.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     * @param  IncomingCall  $call  The call as it arrives.
     * @param  ?string  $record  The record a genuine call is about, which the door names; null for a call
     *                           whose record is not checked.
     */
    private function proofOf(WebhookReceiver $receiver, IncomingCall $call, ?string $record = null): CallProof
    {
        if ($this->provesByAskingBack()) {
            return $this->askedBack($receiver, $call, $record);
        }
        $atDoor = $receiver->prove($call);

        $this->assertInstanceOf(CallProof::class, $atDoor, 'The door proves or refuses a call; it answers a refusal only when it cannot tell now.');
        $this->assertNotSame(CallProofVerdict::AskBack, $atDoor->verdict, 'A receiver that proves at the door answers proven or refused there, and asks back for no call its sender signed.');

        return $atDoor;
    }

    /**
     * A call through both steps of proof by asking back: the door answers ask back and names a record,
     * and asking back for the call as it was stored, with its body and its type and no headers, answers
     * proven or refused. A proven call names the record the door named.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     * @param  IncomingCall  $call  The call as it arrives.
     * @param  ?string  $record  The record the door is to name; null for any.
     */
    private function askedBack(WebhookReceiver $receiver, IncomingCall $call, ?string $record = null): CallProof
    {
        $atDoor = $receiver->prove($call);

        $this->assertInstanceOf(CallProof::class, $atDoor);
        $this->assertSame(CallProofVerdict::AskBack, $atDoor->verdict, 'A call proven by asking back is answered ask back at the door, whatever it says.');
        $this->assertNotNull($atDoor->recordKey);
        if ($record !== null) {
            $this->assertSame($record, $atDoor->recordKey, 'The door names the record the call says it is about.');
        }

        $askedBack = $receiver->askBack(new IncomingCall($call->body, $call->contentType, [], $call->receivedAt));

        $this->assertInstanceOf(CallProof::class, $askedBack, 'Asked back, a receiver proves or refuses a call; it answers a refusal only when its sender cannot be asked now.');
        $this->assertNotSame(CallProofVerdict::AskBack, $askedBack->verdict, 'Asked back, a call is proven or refused.');
        if ($askedBack->verdict === CallProofVerdict::Proven) {
            $this->assertSame($atDoor->recordKey, $askedBack->recordKey, 'A call proven by asking back is about the record the door named.');
        }

        return $askedBack;
    }
}
