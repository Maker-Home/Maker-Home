<?php

declare(strict_types=1);

namespace Plugins\AffiniPay\Tests;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Enums\Integrations\WebhookReceiverAbility;
use Illuminate\Http\Client\Request;
use Plugins\AffiniPay\GatewayApi;
use Tests\Support\Integrations\Conformance\WebhookReceiverConformance;

/**
 * The gateway's events against the webhook receiver's conformance suite (docs/design.md INT-5, INT-9,
 * SEC-26, R351). The gateway signs nothing it posts, so every event is a call to be asked back: a genuine
 * one is an event the gateway keeps, a forged one names an event it does not have, and a changed one
 * names it with another type, since its id and its type are all that is kept of a call and all that is
 * compared. Processing reads the event from the gateway again and answers what its copy reports, and
 * changes nothing.
 */
final class AffiniPayWebhookReceiverTest extends WebhookReceiverConformance
{
    /** The plugin's world, fresh for each test. */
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
     * The plugin, receiving.
     */
    #[\Override]
    protected function receiver(): WebhookReceiver
    {
        return $this->harness->plugin();
    }

    /**
     * An event about a charge, which the gateway keeps under its id.
     *
     * @param  string  $record  The charge's id at the gateway.
     * @param  string  $callId  The event's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function genuineCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return $this->call($this->harness->gateway->recordEvent($callId, 'transaction.completed', AffiniPayHarness::withMethodAsSent($this->transaction($record, 1800))), $at);
    }

    /**
     * An event the gateway never kept: anyone may post to the events address, and nothing signs it.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The event's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function forgedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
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
    protected function staleCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return $this->call($this->harness->gateway->recordEvent($callId, 'transaction.completed', $this->transaction($record, 1800)), $at->modify('+30 days'));
    }

    /**
     * An event the gateway kept, with its type changed: of a call only its id and type are kept and read,
     * so a change to the record it carries changes nothing that is reported.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The event's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function tamperedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $event = $this->harness->gateway->recordEvent($callId, 'transaction.completed', $this->transaction($record, 1800));

        return $this->call([...$event, 'type' => 'transaction.failed', 'data' => $this->transaction($record, 1)], $at);
    }

    /**
     * An event the gateway does not have, so asked back it does not confirm it.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The event's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function unconfirmedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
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
    protected function unsignedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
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
     * What has been asked of the gateway that changes something, which processing an event adds nothing
     * to: it reads the event again, its reports are in its answer, and it changes nothing.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     */
    #[\Override]
    protected function effects(WebhookReceiver $receiver): string
    {
        return (string) count(array_filter($this->harness->gateway->requests(), static fn (Request $request): bool => $request->method() !== 'GET'));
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
    private function call(array $event, \DateTimeImmutable $at): IncomingWebhook
    {
        return new IncomingWebhook((string) json_encode($event, JSON_UNESCAPED_SLASHES), 'application/json', ['user-agent' => 'Gateway-Events/1.0'], $at);
    }

    /**
     * The gateway signs nothing, so every event is proven by asking the gateway for it.
     */
    #[\Override]
    protected function provesByAskingBack(): bool
    {
        return true;
    }

    /**
     * The details of the method its genuine event carries, which are never kept.
     *
     * @return list<string>
     */
    #[\Override]
    protected function neverKept(): array
    {
        return AffiniPayHarness::neverKept();
    }

    /**
     * The gateway signs nothing.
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
     * An event the gateway kept, posted with a link of another host beside it.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function callNamingAnotherAddress(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $event = $this->harness->gateway->recordEvent($callId, 'transaction.completed', $this->transaction($record, 1800));

        return $this->call([...$event, 'links' => ['self' => 'https://elsewhere.example.test/v1/events/'.$callId]], $at);
    }

    /**
     * The host of each request made of the gateway.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     * @return list<string>
     */
    #[\Override]
    protected function senderRequests(WebhookReceiver $receiver): array
    {
        return array_map(static fn (Request $request): string => (string) parse_url($request->url(), PHP_URL_HOST), $this->harness->gateway->requests());
    }

    /**
     * The gateway's one address.
     *
     * @return list<string>
     */
    #[\Override]
    protected function senderHosts(): array
    {
        return [(string) parse_url(GatewayApi::ADDRESS, PHP_URL_HOST)];
    }

    /**
     * Its manifest keeps no header.
     *
     * @return list<string>
     */
    #[\Override]
    protected function keptHeaders(): array
    {
        return [];
    }

    /**
     * Whether its manifest declares that it asks the gateway back, as it does.
     */
    #[\Override]
    protected function verifiesWithSender(): bool
    {
        return in_array(WebhookReceiverAbility::VerifiesWithSender, AffiniPayHarness::manifest()->abilities, true);
    }

    /**
     * Make the gateway fail the next asking back: out of reach, or answering 503.
     *
     * @param  bool  $unreachable  True for out of reach; false for an answer of status 503.
     */
    #[\Override]
    protected function failSender(bool $unreachable): void
    {
        $this->harness->gateway->failNext('GET /v1/events/*', $unreachable ? null : 503, 'server_error');
    }

    /**
     * The gateway signs nothing, so no call to be asked back carries a signature that does not verify:
     * none, where the suite's hook answers a call or none.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function badlySignedCallToAskBack(string $record, string $callId, \DateTimeImmutable $at): null
    {
        return null;
    }
}
