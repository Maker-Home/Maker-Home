<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\WebhookReceiverAbility;
use App\Enums\Integrations\WebhookVerificationStatus;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Integrations\PaymentFields;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * The conformance suite of the `webhookReceiver` contract (INT-5, INT-9, SEC-26, PAY-1, PAY-54, R204, R205,
 * R353, R354): a receiver's own test extends it, and every case runs as the system runs it, the call handed to
 * asking back and to processing as the worker hands it, what the receiver kept of its body with the row's id
 * as its idempotency key and the headers its manifest keeps, never the call as it arrived.
 *
 * The subclass says, as the receiver's manifest says, how its receiver proves a genuine call and whether it
 * asks back at all, gives the calls it asks back for, so no case of asking back is passed by giving none, can
 * make its sender fail, and names the texts its calls carry that must never be kept. There is no age rule on
 * the asking-back path: a sender that signs nothing sends the same event again, for days, until it is
 * answered, and the event's own time is when it was made, so judging its age would refuse the sender's own
 * late retries; what stops a replay there is the sender's id, by which every proven call is named. At the door
 * the age rule stands, since a signed call is signed when it is sent, unless the sender signs no time into a
 * call, which then has no age rule either and is named by its sender's id. A receiver asked back while its
 * sender cannot be reached answers that it cannot tell now, or throws, and never proves or refuses the call,
 * since a call refused for an outage would be wiped and counted as forged.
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
    abstract protected function genuineCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook;

    /**
     * The same call with its proof made by someone without the secret.
     *
     * @param  string  $record  The record's key.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    abstract protected function forgedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook;

    /**
     * A genuine call whose proof was made long before it arrives: one captured and sent again later. For a
     * receiver that proves by asking back, a call its sender confirms, about an event made long before
     * the call arrives, as the sender's own late retry is. For one whose sender signs no time, a call
     * signed as any is and arriving long after it was sent.
     *
     * @param  string  $record  The record's key.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    abstract protected function staleCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook;

    /**
     * A genuine call whose body was changed after its proof was made.
     *
     * @param  string  $record  The record's key.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    abstract protected function tamperedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook;

    /**
     * A call that carries no proof and that its sender, asked back, does not confirm; null for a receiver
     * that does not ask back.
     *
     * @param  string  $record  The record's key.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    abstract protected function unconfirmedCall(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook;

    /**
     * A call that carries no proof, as a sender that is proven by asking it back sends it; null for a
     * receiver that does not ask back.
     *
     * @param  string  $record  The record's key.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    abstract protected function unsignedCall(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook;

    /**
     * A call to be asked back whose signature verified, its sender being still to be asked, as a signed
     * subscription confirmation is; null for a receiver with no such call.
     *
     * @param  string  $record  The record's key.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    abstract protected function signedCallToAskBack(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook;

    /**
     * A genuine call to be asked back whose body names an address of a host that is not its sender's, as
     * a forger would name one; null for a receiver that does not ask back.
     *
     * @param  string  $record  The record's key.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    abstract protected function callNamingAnotherAddress(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook;

    /**
     * The host of each request the receiver has made of its sender to ask about a call, in order; a
     * receiver that never asks back makes none.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     * @return list<string>
     */
    abstract protected function senderRequests(WebhookReceiver $receiver): array;

    /**
     * The hosts its settings fix for asking its sender back; none for a receiver that does not ask back.
     *
     * @return list<string>
     */
    abstract protected function senderHosts(): array;

    /**
     * The headers its manifest keeps once a call is stored, by lower-case name.
     *
     * @return list<string>
     */
    abstract protected function keptHeaders(): array;

    /**
     * Whether the receiver reads its sender's own id for a call, so a call sent again is known (R205).
     */
    abstract protected function namesItsCalls(): bool;

    /**
     * How the receiver proves a genuine call: false at the door, by its signature; true by asking its
     * sender back, for a sender that signs nothing, so the door answers ask back for every call. A receiver
     * that proves its signed calls at the door and asks back for calls of another type, as one with an older
     * unsigned type of notice does, says it proves at the door, and the cases of unsigned calls hold its other
     * type to the same two steps.
     */
    abstract protected function provesByAskingBack(): bool;

    /**
     * Whether its sender signs a call and signs no time into it, so the receiver proves it at the door
     * with no age rule, and names every call it proves by the sender's own id, which is what stops a
     * recorded call from being worked twice (R205). False unless a receiver says so.
     */
    protected function signsNoTime(): bool
    {
        return false;
    }

    /**
     * What processing has done so far, as something to compare: its effect on the core's services.
     */
    abstract protected function effects(WebhookReceiver $receiver): string;

    /**
     * Texts its genuine call carries that what is kept of it must never hold: for a payment company's
     * call, its card's first six digits, a fingerprint of the card, the cardholder's name, a billing
     * address and a security code in any form; none for a receiver whose calls carry nothing of a card.
     *
     * @return list<string>
     */
    abstract protected function neverKept(): array;

    /**
     * Whether the receiver's manifest declares that it asks back ({@see WebhookReceiverAbility::VerifiesWithSender}),
     * read from the manifest.
     */
    abstract protected function verifiesWithSender(): bool;

    /**
     * Make the sender fail the next asking back: unreachable, or answering with status 503. Called only
     * where {@see verifiesWithSender()} is true.
     *
     * @param  bool  $unreachable  True for a sender that cannot be reached; false for one that answers 503.
     */
    abstract protected function failSender(bool $unreachable): void;

    /**
     * A call to be asked back that carries a signature that does not verify; null where the receiver has
     * none such, as one that refuses such a call at the door.
     *
     * @param  string  $record  The record's key.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    abstract protected function badlySignedCallToAskBack(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook;

    public function test_a_receiver_says_as_its_manifest_does_whether_it_asks_back_and_gives_the_calls_it_asks_back_for(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $toAskBack = [
            'an unsigned call' => $this->unsignedCall('record-20', 'call-20', $at),
            'a signed call to be asked back' => $this->signedCallToAskBack('record-21', 'call-21', $at),
        ];
        $given = array_keys(array_filter($toAskBack, static fn (?IncomingWebhook $call): bool => $call !== null));

        if ($this->provesByAskingBack()) {
            $this->assertTrue($this->verifiesWithSender(), 'A receiver that proves by asking back has a manifest that says it asks back.');
        }
        if (! $this->verifiesWithSender()) {
            $this->assertSame([], $given, 'A receiver whose manifest does not say it asks back gives no call to be asked back: its guard refuses an answer of ask back.');
            $this->assertSame([], $this->senderHosts(), 'A receiver that does not ask back fixes no address to ask its sender at.');

            return;
        }
        $this->assertNotSame([], $given, 'A receiver whose manifest says it asks back gives a call to be asked back, so the cases of asking back are run for it.');
        $this->assertNotNull($this->unconfirmedCall('record-22', 'call-22', $at), 'A receiver that asks back gives a call its sender does not confirm.');
        $this->assertNotNull($this->callNamingAnotherAddress('record-23', 'call-23', $at), 'A receiver that asks back gives a call that names another address.');
        $this->assertNotSame([], $this->senderHosts(), 'A receiver that asks back fixes the address it asks its sender at.');
    }

    public function test_a_call_asked_back_while_its_sender_cannot_be_asked_is_neither_proven_nor_refused_and_is_proven_once_it_can(): void
    {
        if (! $this->verifiesWithSender()) {
            $this->addToAssertionCount(1);

            return;
        }
        $at = new \DateTimeImmutable('@1800000000');
        foreach (['unreachable' => true, 'answering 503' => false] as $how => $unreachable) {
            $receiver = $this->receiver();
            $call = $this->unsignedCall('record-24', 'call-24-'.($unreachable ? 'a' : 'b'), $at) ?? $this->signedCallToAskBack('record-24', 'call-24-'.($unreachable ? 'a' : 'b'), $at);
            $this->assertNotNull($call, 'A receiver that asks back gives a call to be asked back.');
            $atDoor = $receiver->verify($call);
            $this->assertInstanceOf(WebhookVerification::class, $atDoor);
            $this->assertSame(WebhookVerificationStatus::VerifyWithSender, $atDoor->status, 'A call to be asked back is answered ask back at the door.');
            $stored = $this->kept($receiver, $call);
            $before = count($this->senderRequests($receiver));

            $this->failSender($unreachable);
            try {
                $result = $receiver->verifyWithSender($stored);
            } catch (\Throwable $thrown) {
                $result = $thrown;
            }

            $this->assertNotInstanceOf(WebhookVerification::class, $result, "Asked back while its sender is {$how}, a receiver answers that it cannot tell now, or throws, and never proves or refuses the call: refused, a genuine call would be wiped and counted as forged.");
            if ($result instanceof Refusal) {
                $this->assertSame(RefusalCode::Unavailable, $result->code, "Asked back while its sender is {$how}, a receiver that answers a refusal answers that it cannot tell now.");
            }
            foreach (array_slice($this->senderRequests($receiver), $before) as $host) {
                $this->assertContains($host, $this->senderHosts(), 'Asking back asks only an address fixed in the settings.');
            }
            $again = $receiver->verifyWithSender($stored);
            $this->assertInstanceOf(WebhookVerification::class, $again);
            $this->assertSame([WebhookVerificationStatus::Verified, $atDoor->recordKey], [$again->status, $again->recordKey], "Once its sender answers again, the call that waited while it was {$how} is proven.");
        }
    }

    public function test_a_call_to_be_asked_back_whose_signature_does_not_verify_never_says_it_did(): void
    {
        $call = $this->badlySignedCallToAskBack('record-25', 'call-25', new \DateTimeImmutable('@1800000000'));
        if ($call === null) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->askedBack($this->receiver(), $call, 'record-25', false);
    }

    public function test_a_proof_says_why_in_plain_words_and_names_a_call_by_nothing_that_reads_as_a_card_s_number(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $receiver = $this->receiver();
        $proofs = [
            'a genuine call' => $this->proofOf($receiver, $this->genuineCall('record-26', 'call-26', $at), 'record-26'),
            'a forged call' => $this->proofOf($receiver, $this->forgedCall('record-26', 'call-27', $at)),
            'a changed call' => $this->proofOf($receiver, $this->tamperedCall('record-26', 'call-28', $at)),
        ];
        $unsigned = $this->unsignedCall('record-26', 'call-29', $at);
        if ($unsigned !== null) {
            $proofs['an unsigned call'] = $this->askedBack($receiver, $unsigned, 'record-26');
        }
        $unconfirmed = $this->unconfirmedCall('record-26', 'call-30', $at);
        if ($unconfirmed !== null) {
            $proofs['a call its sender does not confirm'] = $this->askedBack($receiver, $unconfirmed, null, $this->provesByAskingBack() ? false : null);
        }

        foreach ($proofs as $what => $proof) {
            $this->assertTrue(PaymentFields::isWords($proof->reason), "The reason given for {$what} is plain words that hold no card's number, since an admin reads it.");
            if ($proof->eventId !== null) {
                $this->assertFalse(PaymentCardDigits::otherText()->holds($proof->eventId), "The sender's id for {$what} holds what could be a card's number, and it outlives the call's body.");
            }
        }
        $this->assertContains(WebhookVerificationStatus::Refused, array_map(static fn (WebhookVerification $proof): WebhookVerificationStatus => $proof->status, $proofs), 'A reason was read.');
    }

    public function test_what_is_kept_of_a_genuine_call_holds_nothing_it_must_not_and_is_processed_as_the_whole_call(): void
    {
        $call = $this->genuineCall('record-5', 'call-8', new \DateTimeImmutable('@1800000000'));
        $this->proofOf($this->receiver(), $call, 'record-5');

        $kept = $this->kept($this->receiver(), $call);

        $this->assertFalse(PaymentCardDigits::otherText()->holds($kept->body), 'What is kept of a call holds what could be a card\'s number.');
        foreach ($this->neverKept() as $text) {
            $this->assertStringContainsString($text, $call->body, 'A text never kept is one the call carries.');
            $this->assertStringNotContainsString($text, $kept->body, 'What is kept of a call holds a text that is never kept.');
        }
        $whole = $this->receiver()->handle(new IncomingWebhook($call->body, $call->contentType, [], $call->receivedAt));
        $this->assertEquals($whole, $this->receiver()->handle($kept), 'What is kept of a call is processed as the whole call is.');
    }

    public function test_a_genuine_call_is_proven_and_names_its_record(): void
    {
        $proof = $this->proofOf($this->receiver(), $this->genuineCall('record-1', 'call-1', new \DateTimeImmutable('@1800000000')), 'record-1');

        $this->assertSame(WebhookVerificationStatus::Verified, $proof->status);
        $this->assertSame('record-1', $proof->recordKey);
        $this->assertNull($proof->response, 'An ordinary call is answered with no body.');
    }

    public function test_a_call_its_sender_sends_again_is_named_by_the_same_sender_s_id_and_another_call_by_another(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $receiver = $this->receiver();

        $first = $this->proofOf($receiver, $this->genuineCall('record-1', 'call-1', $at), 'record-1');
        $again = $this->proofOf($receiver, $this->genuineCall('record-1', 'call-1', $at->modify('+30 seconds')), 'record-1');
        $another = $this->proofOf($receiver, $this->genuineCall('record-1', 'call-2', $at), 'record-1');

        foreach ([$first, $again, $another] as $proof) {
            $this->assertSame(WebhookVerificationStatus::Verified, $proof->status);
        }
        if ($this->provesByAskingBack()) {
            $this->assertTrue($this->namesItsCalls(), 'A receiver that proves by asking back names every call it proves.');
        }
        if ($this->signsNoTime()) {
            $this->assertTrue($this->namesItsCalls(), 'A receiver whose sender signs no time names every call it proves.');
        }
        if (! $this->namesItsCalls()) {
            $this->assertSame([null, null, null], [$first->eventId, $again->eventId, $another->eventId], 'A receiver that reads no sender\'s id names no call.');

            return;
        }
        $this->assertNotNull($first->eventId, 'A receiver that reads its sender\'s id names each call.');
        $this->assertSame($first->eventId, $again->eventId, 'The same call is named the same each time it is sent.');
        $this->assertNotNull($another->eventId);
        $this->assertNotSame($first->eventId, $another->eventId, 'Another call is named another.');
    }

    public function test_a_forged_call_is_refused_with_a_reason(): void
    {
        $proof = $this->proofOf($this->receiver(), $this->forgedCall('record-1', 'call-2', new \DateTimeImmutable('@1800000000')));

        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
        $this->assertNotSame('', (string) $proof->reason);
        $this->assertNull($proof->response, 'A call not proven is given no answer of the plugin\'s.');
    }

    public function test_a_genuine_call_signed_long_before_it_arrives_is_refused_with_a_reason(): void
    {
        if ($this->provesByAskingBack()) {
            $this->addToAssertionCount(1);

            return;
        }
        if ($this->signsNoTime()) {
            $this->addToAssertionCount(1);

            return;
        }
        $proof = $this->proofOf($this->receiver(), $this->staleCall('record-1', 'call-5', new \DateTimeImmutable('@1800000000')));

        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
        $this->assertNotSame('', (string) $proof->reason);
    }

    public function test_a_call_of_a_sender_that_signs_no_time_signed_long_before_it_arrives_is_proven_and_named(): void
    {
        if (! $this->signsNoTime() || $this->provesByAskingBack()) {
            $this->addToAssertionCount(1);

            return;
        }

        $proof = $this->proofOf($this->receiver(), $this->staleCall('record-1', 'call-5', new \DateTimeImmutable('@1800000000')));

        $this->assertSame([WebhookVerificationStatus::Verified, 'record-1'], [$proof->status, $proof->recordKey], 'A sender that signs no time has no age rule: a call signed long before it arrives is proven.');
        $this->assertNotNull($proof->eventId, 'With no age rule, a call is named by its sender\'s id, since nothing else stops a recorded call being worked twice.');
    }

    public function test_a_genuine_call_asked_back_long_after_its_event_was_made_is_still_proven(): void
    {
        if (! $this->provesByAskingBack()) {
            $this->addToAssertionCount(1);

            return;
        }

        $proof = $this->proofOf($this->receiver(), $this->staleCall('record-1', 'call-5', new \DateTimeImmutable('@1800000000')), 'record-1');

        $this->assertSame([WebhookVerificationStatus::Verified, 'record-1'], [$proof->status, $proof->recordKey], 'Asking back has no age rule: a sender that signs nothing retries for days, and a repeat is stopped by its sender\'s id, not by its age.');
    }

    public function test_a_genuine_call_whose_body_was_changed_is_refused_with_a_reason(): void
    {
        $proof = $this->proofOf($this->receiver(), $this->tamperedCall('record-1', 'call-6', new \DateTimeImmutable('@1800000000')));

        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
        $this->assertNotSame('', (string) $proof->reason);
    }

    public function test_processing_a_call_twice_has_no_further_effect(): void
    {
        $receiver = $this->receiver();
        $stored = $this->kept($receiver, $this->genuineCall('record-2', 'call-3', new \DateTimeImmutable('@1800000000')));

        $first = $receiver->handle($stored);
        $once = $this->effects($receiver);
        $second = $receiver->handle($stored);

        $this->assertInstanceOf(WebhookResult::class, $first);
        $this->assertInstanceOf(WebhookResult::class, $second);
        $this->assertSame($once, $this->effects($receiver), 'Processing a call again under its key has no further effect.');
    }

    public function test_a_receiver_that_asks_back_asks_for_an_unsigned_call_and_proves_the_genuine_one(): void
    {
        $call = $this->unsignedCall('record-3', 'call-4', new \DateTimeImmutable('@1800000000'));
        if ($call === null) {
            $this->assertFalse($this->provesByAskingBack(), 'A receiver that proves by asking back says what an unsigned call is.');

            return;
        }

        $askedBack = $this->askedBack($this->receiver(), $call, 'record-3');

        $this->assertSame([WebhookVerificationStatus::Verified, 'record-3'], [$askedBack->status, $askedBack->recordKey]);
    }

    public function test_a_call_its_sender_sends_again_by_the_asking_back_path_is_named_alike_and_another_otherwise(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $receiver = $this->receiver();
        $call = $this->unsignedCall('record-8', 'call-11', $at);
        if ($call === null) {
            $this->assertFalse($this->provesByAskingBack());

            return;
        }

        $first = $this->askedBack($receiver, $call, 'record-8');
        $again = $this->askedBack($receiver, new IncomingWebhook($call->body, $call->contentType, $call->headers, $at->modify('+1 day')), 'record-8');
        $other = $this->unsignedCall('record-8', 'call-12', $at);
        $another = $this->askedBack($receiver, $other ?? $call, 'record-8');

        $this->assertNotNull($first->eventId, 'A call proven by asking back is named, since nothing else stops it being posted again.');
        $this->assertSame($first->eventId, $again->eventId, 'The same call sent again, a day later, is named the same.');
        $this->assertNotSame($first->eventId, $another->eventId, 'Another call is named another.');
    }

    public function test_a_signed_call_still_to_be_asked_back_says_its_signature_verified(): void
    {
        $call = $this->signedCallToAskBack('record-9', 'call-13', new \DateTimeImmutable('@1800000000'));
        if ($call === null) {
            $this->addToAssertionCount(1);

            return;
        }

        $askedBack = $this->askedBack($this->receiver(), $call, 'record-9', true);

        $this->assertSame(WebhookVerificationStatus::Verified, $askedBack->status);
    }

    public function test_a_call_that_names_another_address_is_asked_of_its_fixed_sender_alone(): void
    {
        $call = $this->callNamingAnotherAddress('record-10', 'call-14', new \DateTimeImmutable('@1800000000'));
        if ($call === null) {
            $this->assertSame([], $this->senderHosts(), 'A receiver that asks back says what a call naming another address is.');

            return;
        }
        $receiver = $this->receiver();

        $this->askedBack($receiver, $call, 'record-10', null);

        $this->assertNotSame([], $this->senderRequests($receiver), 'Asking back asks the sender.');
        foreach ($this->senderRequests($receiver) as $host) {
            $this->assertContains($host, $this->senderHosts(), 'Only an address fixed in the settings is asked, never one the call names.');
        }
    }

    public function test_a_receiver_that_asks_back_refuses_a_call_its_sender_does_not_confirm(): void
    {
        $call = $this->unconfirmedCall('record-4', 'call-7', new \DateTimeImmutable('@1800000000'));
        if ($call === null) {
            $this->assertFalse($this->provesByAskingBack(), 'A receiver that proves by asking back says what a call its sender does not confirm is.');

            return;
        }

        $askedBack = $this->askedBack($this->receiver(), $call, null, $this->provesByAskingBack() ? false : null);

        $this->assertSame(WebhookVerificationStatus::Refused, $askedBack->status);
        $this->assertNotSame('', (string) $askedBack->reason);
        $this->assertNull($askedBack->response, 'A call not proven is given no answer of the plugin\'s.');
    }

    /**
     * What the system finds of a call, by the path the subclass names: the door's answer for a receiver
     * that proves at the door, which is then never ask back; for one that proves by asking back, the
     * answer of asking back for the call the door stored to be asked about.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     * @param  IncomingWebhook  $call  The call as it arrives.
     * @param  ?string  $record  The record a genuine call is about, which the door names; null for a call
     *                           whose record is not checked.
     */
    private function proofOf(WebhookReceiver $receiver, IncomingWebhook $call, ?string $record = null): WebhookVerification
    {
        if ($this->provesByAskingBack()) {
            return $this->askedBack($receiver, $call, $record);
        }
        $atDoor = $receiver->verify($call);

        $this->assertInstanceOf(WebhookVerification::class, $atDoor, 'The door proves or refuses a call; it answers a refusal only when it cannot tell now.');
        $this->assertNotSame(WebhookVerificationStatus::VerifyWithSender, $atDoor->status, 'A receiver that proves at the door answers proven or refused there, and asks back for no call its sender signed.');

        return $atDoor;
    }

    /**
     * A call through both steps of proof by asking back: the door answers ask back and names a record,
     * says its signature verified only where the subclass says it did, and asks the sender nothing; and
     * asking back for the call as the worker hands it, with what was kept of its body, its row's id and
     * the headers its manifest keeps, answers proven or refused, having asked the sender at most once, at
     * an address fixed in the settings, and once for a call it proves. A proven call names the record the
     * door named and the sender's id for it.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     * @param  IncomingWebhook  $call  The call as it arrives.
     * @param  ?string  $record  The record the door is to name; null for any.
     * @param  ?bool  $signed  Whether the call's signature verified; null where the case does not say, as
     *                         for a call its sender does not confirm from a receiver that proves other
     *                         calls at the door, which may be signed or not.
     */
    private function askedBack(WebhookReceiver $receiver, IncomingWebhook $call, ?string $record = null, ?bool $signed = false): WebhookVerification
    {
        $before = count($this->senderRequests($receiver));
        $atDoor = $receiver->verify($call);

        $this->assertInstanceOf(WebhookVerification::class, $atDoor);
        $this->assertSame(WebhookVerificationStatus::VerifyWithSender, $atDoor->status, 'A call proven by asking back is answered ask back at the door, whatever it says.');
        $this->assertNotNull($atDoor->recordKey);
        if ($record !== null) {
            $this->assertSame($record, $atDoor->recordKey, 'The door names the record the call says it is about.');
        }
        if ($signed !== null) {
            $this->assertSame($signed, $atDoor->signed, $signed ? 'A call whose signature verified says so.' : 'A call whose signature did not verify never says it did, so the count of its address holds it.');
        }
        $this->assertCount($before, $this->senderRequests($receiver), 'The door asks the sender nothing: anyone may call it.');

        $askedBack = $receiver->verifyWithSender($this->kept($receiver, $call));

        $this->assertInstanceOf(WebhookVerification::class, $askedBack, 'Asked back, a receiver proves or refuses a call; it answers a refusal only when its sender cannot be asked now.');
        $this->assertNotSame(WebhookVerificationStatus::VerifyWithSender, $askedBack->status, 'Asked back, a call is proven or refused.');
        $asked = array_slice($this->senderRequests($receiver), $before);
        $this->assertLessThanOrEqual(1, count($asked), 'Asking back asks the sender once.');
        foreach ($asked as $host) {
            $this->assertContains($host, $this->senderHosts(), 'Asking back asks only an address fixed in the settings.');
        }
        if ($askedBack->status === WebhookVerificationStatus::Verified) {
            $this->assertCount(1, $asked, 'A call proven by asking back was asked of its sender, never judged by its body alone.');
            $this->assertSame($atDoor->recordKey, $askedBack->recordKey, 'A call proven by asking back is about the record the door named.');
            $this->assertNotNull($askedBack->eventId, 'A call proven by asking back names the sender\'s id for it.');
        }

        return $askedBack;
    }

    /**
     * A call as the worker hands it once it is stored: what the receiver keeps of it, asked as the door
     * asks it of the call as it arrived, with its type, the headers its manifest keeps, and its row's id as
     * the idempotency key, the same each time it is handed.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     * @param  IncomingWebhook  $call  The call as it arrives.
     */
    protected function kept(WebhookReceiver $receiver, IncomingWebhook $call): IncomingWebhook
    {
        $kept = $receiver->redact($call);

        $this->assertIsString($kept, 'A receiver says what is kept of a call it took.');

        return new IncomingWebhook($kept, $call->contentType, array_intersect_key($call->headers, array_flip($this->keptHeaders())), $call->receivedAt, 'StoredCallRow00000000001');
    }
}
