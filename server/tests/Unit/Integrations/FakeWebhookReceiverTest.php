<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\IncomingCall;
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

    /**
     * A fake receiver with its secret.
     */
    #[\Override]
    protected function receiver(): WebhookReceiver
    {
        return new FakeWebhookReceiver(self::SECRET);
    }

    /**
     * A call signed with the fake's secret.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function genuineCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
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
    protected function forgedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        return $this->signed('a-guessed-secret', $record, $callId, $at);
    }

    /**
     * A call that carries no signature, which the fake asks back.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function unsignedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        return new IncomingCall((string) json_encode(['record' => $record, 'id' => $callId]), 'application/json', [], $at);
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
    private function signed(string $secret, string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        $body = (string) json_encode(['record' => $record, 'id' => $callId]);

        return new IncomingCall($body, 'application/json', FakeWebhookReceiver::signatureHeaders($secret, $body, $at->getTimestamp()), $at);
    }
}
