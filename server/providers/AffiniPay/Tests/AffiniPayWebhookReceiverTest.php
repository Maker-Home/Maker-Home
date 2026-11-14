<?php

declare(strict_types=1);

namespace Providers\AffiniPay\Tests;

use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\WebhookReceiver;
use Tests\Support\Integrations\Conformance\WebhookReceiverConformance;

/**
 * The gateway's events against the webhook receiver's conformance suite (docs/design.md INT-5, INT-9,
 * SEC-26). The gateway signs nothing it posts, so every event is a call to be asked back: a genuine one is
 * an event the gateway keeps, a forged or changed one says other than the gateway's copy, and one the
 * gateway does not confirm is an event it does not have. Processing answers what the event reports and
 * asks and changes nothing.
 */
final class AffiniPayWebhookReceiverTest extends WebhookReceiverConformance
{
    /** The provider's world, fresh for each test. */
    private AffiniPayHarness $harness;

    /**
     * A fresh world.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new AffiniPayHarness;
    }

    /**
     * The provider, receiving.
     */
    #[\Override]
    protected function receiver(): WebhookReceiver
    {
        return $this->harness->provider();
    }

    /**
     * An event about a charge, which the gateway keeps under its id.
     *
     * @param  string  $record  The charge's id at the gateway.
     * @param  string  $callId  The event's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function genuineCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        return $this->call($this->harness->gateway->recordEvent($callId, 'transaction.completed', $this->transaction($record, 1800)), $at);
    }

    /**
     * An event the gateway never kept: anyone may post to the events address, and nothing signs it.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The event's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function forgedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        return $this->call(['id' => $callId.'-forged', 'type' => 'transaction.completed', 'created' => $at->format('Y-m-d\TH:i:s.v\Z'), 'data' => $this->transaction($record, 1800)], $at);
    }

    /**
     * An event the gateway kept, posted again long after: the gateway's own retries end after a day.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The event's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function staleCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        return $this->call($this->harness->gateway->recordEvent($callId, 'transaction.completed', $this->transaction($record, 1800)), $at->modify('+30 days'));
    }

    /**
     * An event the gateway kept, with its amount changed.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The event's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function tamperedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        $event = $this->harness->gateway->recordEvent($callId, 'transaction.completed', $this->transaction($record, 1800));

        return $this->call([...$event, 'data' => $this->transaction($record, 1)], $at);
    }

    /**
     * An event the gateway does not have, so asked back it does not confirm it.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The event's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function unconfirmedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        return $this->forgedCall($record, $callId, $at);
    }

    /**
     * Every event of the gateway is unsigned: a genuine one is proven by asking.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The event's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function unsignedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        return $this->genuineCall($record, $callId, $at);
    }

    /**
     * A proven event is named by the gateway's id for it.
     */
    #[\Override]
    protected function namesItsCalls(): bool
    {
        return true;
    }

    /**
     * What has been asked of the gateway, which processing an event adds nothing to: its reports are in
     * its answer, and it changes nothing.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     */
    #[\Override]
    protected function effects(WebhookReceiver $receiver): string
    {
        return (string) count($this->harness->gateway->requests());
    }

    /**
     * A charge as the gateway holds it, under the system's reference it was sent with.
     *
     * @param  string  $id  Its id at the gateway.
     * @param  int  $amount  What it took, in cents.
     * @return array<string, mixed>
     */
    private function transaction(string $id, int $amount): array
    {
        return ['id' => $id, 'type' => 'CHARGE', 'status' => 'COMPLETED', 'amount' => $amount, 'currency' => 'USD', 'auto_capture' => true, 'created' => $this->harness->clock->now()->format('Y-m-d\TH:i:s.v\Z'), 'data' => ['systemReference' => 'conformance-charge-reference']];
    }

    /**
     * An event as the gateway posts it, arriving at a moment.
     *
     * @param  array<string, mixed>  $event  The event.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    private function call(array $event, \DateTimeImmutable $at): IncomingCall
    {
        return new IncomingCall((string) json_encode($event, JSON_UNESCAPED_SLASHES), 'application/json', ['user-agent' => 'Gateway-Events/1.0'], $at);
    }

    /**
     * The gateway signs nothing, so every event is proven by asking the gateway for it.
     */
    #[\Override]
    protected function provesByAskingBack(): bool
    {
        return true;
    }
}
