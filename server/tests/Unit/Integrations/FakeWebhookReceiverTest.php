<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\WebhookReceiver;
use Tests\Support\Integrations\Conformance\WebhookReceiverConformance;
use Tests\Support\Integrations\FakeWebhookReceiver;

/**
 * The fake webhook receiver passes its contract's conformance suite (docs/design.md INT-5, SEC-26).
 */
final class FakeWebhookReceiverTest extends WebhookReceiverConformance
{
    /** The fake's signing secret, for the tests alone. */
    private const string SECRET = 'conformance-signing-secret';

    /** A note its calls carry that it does not read. */
    private const string NOT_KEPT = 'a note the receiver never reads';

    /** The receiver of the case being run, one for each case, so its sender can be made to fail. */
    private ?FakeWebhookReceiver $current = null;

    /**
     * A fake receiver with its secret, the same throughout a case.
     */
    #[\Override]
    protected function receiver(): WebhookReceiver
    {
        return $this->current ??= new FakeWebhookReceiver(self::SECRET);
    }

    /**
     * It asks back for a call that carries no signature, as its manifest would say.
     */
    #[\Override]
    protected function verifiesWithSender(): bool
    {
        return true;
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
        $this->assertInstanceOf(FakeWebhookReceiver::class, $receiver);
        $receiver->senderFails = $unreachable;
    }

    /**
     * A call whose signature does not verify is refused at the door, so none is to be asked back.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function badlySignedCallToAskBack(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        return null;
    }

    /**
     * A call signed with the fake's secret.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function genuineCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return $this->signed(self::SECRET, $record, $callId, $at);
    }

    /**
     * A call signed with a secret that is not the fake's.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function forgedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return $this->signed('a-guessed-secret', $record, $callId, $at);
    }

    /**
     * A call signed with the fake's secret an hour before it arrives.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function staleCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $signed = $this->signed(self::SECRET, $record, $callId, $at->modify('-1 hour'));

        return new IncomingWebhook($signed->body, $signed->contentType, $signed->headers, $at);
    }

    /**
     * A call signed with the fake's secret, with another record put in its body afterwards.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function tamperedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $signed = $this->signed(self::SECRET, $record, $callId, $at);

        return new IncomingWebhook((string) json_encode(['record' => $record.'-other', 'id' => $callId]), $signed->contentType, $signed->headers, $at);
    }

    /**
     * A call with no signature whose body says it is not genuine, which the fake's sender does not confirm.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function unconfirmedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return new IncomingWebhook((string) json_encode(['record' => $record, 'id' => $callId, 'genuine' => false]), 'application/json', [], $at);
    }

    /**
     * A call that carries no signature, which the fake asks back.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function unsignedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return new IncomingWebhook((string) json_encode(['record' => $record, 'id' => $callId]), 'application/json', [], $at);
    }

    /**
     * The fake reads no sender's id.
     */
    #[\Override]
    protected function namesItsCalls(): bool
    {
        return false;
    }

    /**
     * The ids the fake has processed, in order.
     *
     * @param  WebhookReceiver  $receiver  The fake.
     */
    #[\Override]
    protected function effects(WebhookReceiver $receiver): string
    {
        $this->assertInstanceOf(FakeWebhookReceiver::class, $receiver);

        return implode(',', $receiver->processed);
    }

    /**
     * A call signed with a secret at its moment of arrival.
     *
     * @param  string  $secret  The secret it is signed with.
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    private function signed(string $secret, string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $body = (string) json_encode(['record' => $record, 'id' => $callId, 'note' => self::NOT_KEPT]);

        return new IncomingWebhook($body, 'application/json', FakeWebhookReceiver::signatureHeaders($secret, $body, $at->getTimestamp()), $at);
    }

    /**
     * A signed call is proven at the door; only a call that carries no signature is asked back.
     */
    #[\Override]
    protected function provesByAskingBack(): bool
    {
        return false;
    }

    /**
     * The note its calls carry, which it does not read and so does not keep.
     *
     * @return list<string>
     */
    #[\Override]
    protected function neverKept(): array
    {
        return [self::NOT_KEPT];
    }

    /**
     * It has no call that is signed and still to be asked back.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function signedCallToAskBack(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        return null;
    }

    /**
     * A call with no signature that names an address of its own to be asked at.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function callNamingAnotherAddress(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return new IncomingWebhook((string) json_encode(['record' => $record, 'id' => $callId, 'confirmAt' => 'https://elsewhere.example.test/confirm']), 'application/json', [], $at);
    }

    /**
     * The host of each request the fake made of its sender.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     * @return list<string>
     */
    #[\Override]
    protected function senderRequests(WebhookReceiver $receiver): array
    {
        $this->assertInstanceOf(FakeWebhookReceiver::class, $receiver);

        return $receiver->askedOf;
    }

    /**
     * Its sender is asked at one host.
     *
     * @return list<string>
     */
    #[\Override]
    protected function senderHosts(): array
    {
        return [FakeWebhookReceiver::SENDER_HOST];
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
}
