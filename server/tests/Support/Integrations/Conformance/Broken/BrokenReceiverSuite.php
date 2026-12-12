<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance\Broken;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\WebhookReceiver;
use Tests\Support\Integrations\Conformance\WebhookReceiverConformance;

/**
 * The webhook receiver's conformance suite run against {@see BrokenWebhookReceiver}, with one flaw or
 * none, so a test can run each case and see it pass for the faithful receiver and fail for a broken one.
 * It is not a test of its own: nothing collects it, and the test that uses it names each case it runs.
 * Asked to, or for the flaw of a receiver whose sender signs no time, it runs against the receiver made to
 * prove at the door: every call its sender sends is signed and carries no time, and nothing is asked back.
 */
final class BrokenReceiverSuite extends WebhookReceiverConformance
{
    /** The receiver of the case being run. */
    private ?BrokenWebhookReceiver $current = null;

    /** How the receiver is broken; null for not at all. */
    private ?BrokenReceiverFlaw $flaw = null;

    /** Whether the receiver proves at the door, its sender signing no time. */
    private bool $atTheDoor = false;

    /**
     * The suite against a receiver broken in one way, or not at all.
     *
     * @param  non-empty-string  $case  The case to be run.
     * @param  ?BrokenReceiverFlaw  $flaw  The flaw.
     * @param  bool  $atTheDoor  Whether the receiver proves at the door, its sender signing no time; so
     *                           always for the flaw of such a receiver.
     */
    public static function with(string $case, ?BrokenReceiverFlaw $flaw, bool $atTheDoor = false): self
    {
        $suite = new self($case);
        $suite->flaw = $flaw;
        $suite->atTheDoor = $atTheDoor || $flaw === BrokenReceiverFlaw::SignsNoTimeAndNamesNoCall;

        return $suite;
    }

    /**
     * The receiver, one for each case, so the calls its sender sent are known to it.
     */
    #[\Override]
    protected function receiver(): WebhookReceiver
    {
        return $this->current ??= new BrokenWebhookReceiver($this->flaw, $this->atTheDoor);
    }

    /**
     * A call its sender sent.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function genuineCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return $this->sent(['record' => $record, 'id' => $callId, 'at' => (string) $at->getTimestamp()], $at);
    }

    /**
     * A call its sender never sent.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function forgedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return new IncomingWebhook((string) json_encode(['record' => $record, 'id' => $callId.'-forged']), 'application/json', [], $at);
    }

    /**
     * A call its sender sent about an event made at a moment, arriving a day after.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When its event was made.
     */
    #[\Override]
    protected function staleCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return $this->sent(['record' => $record, 'id' => $callId, 'at' => (string) $at->getTimestamp()], $at->modify('+1 day'));
    }

    /**
     * A call its sender sent, its record changed since.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function tamperedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $this->sent(['record' => $record, 'id' => $callId], $at);

        return new IncomingWebhook((string) json_encode(['record' => $record.'-other', 'id' => $callId]), 'application/json', [], $at);
    }

    /**
     * A call its sender never sent, which it does not confirm; none at the door, which asks nobody.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function unconfirmedCall(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        return $this->atTheDoor ? null : $this->forgedCall($record, $callId, $at);
    }

    /**
     * Every call carries no proof; none at the door, where every call is signed, nor where the subclass is
     * broken so.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function unsignedCall(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        return $this->atTheDoor || $this->flaw === BrokenReceiverFlaw::GivesNoCallToAskBack ? null : $this->genuineCall($record, $callId, $at);
    }

    /**
     * A call its sender sent and signed, to be asked back; none at the door, nor where the subclass is
     * broken so.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function signedCallToAskBack(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        if ($this->atTheDoor || $this->flaw === BrokenReceiverFlaw::GivesNoCallToAskBack) {
            return null;
        }
        $call = $this->genuineCall($record, $callId, $at);

        return new IncomingWebhook($call->body, $call->contentType, [BrokenWebhookReceiver::SIGNATURE => hash_hmac('sha256', $call->body, BrokenWebhookReceiver::SECRET)], $at);
    }

    /**
     * A call its sender sent, with a signature that is not the HMAC of its body; none at the door, which
     * refuses such a call there.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function badlySignedCallToAskBack(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        if ($this->atTheDoor) {
            return null;
        }
        $call = $this->genuineCall($record, $callId, $at);

        return new IncomingWebhook($call->body, $call->contentType, [BrokenWebhookReceiver::SIGNATURE => hash_hmac('sha256', $call->body, 'a-guessed-secret')], $at);
    }

    /**
     * Its receiver asks back, as its manifest would say, but at the door, which asks nobody; where the
     * subclass is broken so, it says it does not.
     */
    #[\Override]
    protected function verifiesWithSender(): bool
    {
        return ! $this->atTheDoor && $this->flaw !== BrokenReceiverFlaw::DeclaresNoAskingBack;
    }

    /**
     * Make its sender fail the next asking back.
     *
     * @param  bool  $unreachable  Whether it cannot be reached, as against answering 503.
     */
    #[\Override]
    protected function failSender(bool $unreachable): void
    {
        $receiver = $this->receiver();
        $this->assertInstanceOf(BrokenWebhookReceiver::class, $receiver);
        $receiver->senderFails = $unreachable;
    }

    /**
     * A call its sender sent that names an address of another host; none at the door, which asks nobody.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function callNamingAnotherAddress(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        if ($this->atTheDoor) {
            return null;
        }

        return $this->sent(['record' => $record, 'id' => $callId, 'confirmAt' => 'https://elsewhere.example.test/confirm'], $at);
    }

    /**
     * The host of each request the receiver made of its sender.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     * @return list<string>
     */
    #[\Override]
    protected function senderRequests(WebhookReceiver $receiver): array
    {
        $this->assertInstanceOf(BrokenWebhookReceiver::class, $receiver);

        return $receiver->asked;
    }

    /**
     * Its sender is asked at one host; at the door, at none.
     *
     * @return list<string>
     */
    #[\Override]
    protected function senderHosts(): array
    {
        return $this->atTheDoor ? [] : [BrokenWebhookReceiver::SENDER_HOST];
    }

    /**
     * It keeps no header.
     *
     * @return list<string>
     */
    #[\Override]
    protected function keptHeaders(): array
    {
        return [];
    }

    /**
     * Its calls carry nothing of a card, and it keeps them whole.
     *
     * @return list<string>
     */
    #[\Override]
    protected function neverKept(): array
    {
        return [];
    }

    /**
     * It names every call it proves, but for the flaw that names none.
     */
    #[\Override]
    protected function namesItsCalls(): bool
    {
        return $this->flaw !== BrokenReceiverFlaw::SignsNoTimeAndNamesNoCall;
    }

    /**
     * Every call is proven by asking its sender back, but at the door.
     */
    #[\Override]
    protected function provesByAskingBack(): bool
    {
        return ! $this->atTheDoor;
    }

    /**
     * The receiver that proves at the door stands for one whose sender signs no time.
     */
    #[\Override]
    protected function signsNoTime(): bool
    {
        return $this->atTheDoor;
    }

    /**
     * What processing has done.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     */
    #[\Override]
    protected function effects(WebhookReceiver $receiver): string
    {
        $this->assertInstanceOf(BrokenWebhookReceiver::class, $receiver);

        return implode(',', $receiver->effects);
    }

    /**
     * A call its sender sends, which it then confirms.
     *
     * @param  array<string, string>  $data  The body's fields.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    private function sent(array $data, \DateTimeImmutable $at): IncomingWebhook
    {
        $body = (string) json_encode($data, JSON_UNESCAPED_SLASHES);
        $receiver = $this->receiver();
        $this->assertInstanceOf(BrokenWebhookReceiver::class, $receiver);
        $receiver->sends($data['id'], $body);

        return new IncomingWebhook($body, 'application/json', $this->atTheDoor ? [BrokenWebhookReceiver::SIGNATURE => hash_hmac('sha256', $body, BrokenWebhookReceiver::SECRET)] : [], $at);
    }
}
