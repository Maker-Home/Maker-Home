<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Enums\Integrations\PaymentOutcome;
use App\Support\Memberships\Money;
use Tests\Support\Integrations\Conformance\WebhookReceiverConformance;
use Tests\Support\Integrations\FakePaymentGateway;
use Tests\Support\Integrations\FakePaymentPlugin;
use Tests\Support\Integrations\FakeWebhookReceiver;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Integrations\PluginScript;
use Tests\Support\Integrations\StoppedClock;

/**
 * The fake payment plugin's incoming calls pass the webhook receiver's conformance suite
 * (docs/design.md INT-5, INT-9, SEC-26): processing answers what the call reports and changes nothing of
 * its own, so a call processed twice has no further effect, and the core takes the same report once.
 */
final class FakePaymentReceiverTest extends WebhookReceiverConformance
{
    /** The secret its calls are signed with. */
    private const string SECRET = 'fake-receiver-secret';

    private FakePaymentGateway $provider;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = new FakePaymentGateway;
    }

    /**
     * The fake, receiving.
     */
    #[\Override]
    protected function receiver(): WebhookReceiver
    {
        return new FakePaymentPlugin(
            new PluginContext('FakePayments', new PluginSettings([FakePaymentPlugin::SECRET_SETTING => self::SECRET]), new MemoryPluginStore),
            $this->provider,
            new PluginScript,
            new StoppedClock(new \DateTimeImmutable('@1800000000')),
        );
    }

    /**
     * A call reporting a charge, signed when it arrives.
     *
     * @param  string  $record  The charge's id at the company.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function genuineCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $body = $this->body($record, $callId);

        return new IncomingWebhook($body, 'application/json', FakeWebhookReceiver::signatureHeaders(self::SECRET, $body, $at->getTimestamp()), $at);
    }

    /**
     * The call, signed with another secret.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function forgedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $body = $this->body($record, $callId);

        return new IncomingWebhook($body, 'application/json', FakeWebhookReceiver::signatureHeaders('another-secret', $body, $at->getTimestamp()), $at);
    }

    /**
     * The call, signed an hour before it arrives.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function staleCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $body = $this->body($record, $callId);

        return new IncomingWebhook($body, 'application/json', FakeWebhookReceiver::signatureHeaders(self::SECRET, $body, $at->getTimestamp() - 3600), $at);
    }

    /**
     * The call, with its body changed after it was signed.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function tamperedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $signed = $this->genuineCall($record, $callId, $at);

        return new IncomingWebhook(str_replace('"amount":1800', '"amount":1', $signed->body), 'application/json', $signed->headers, $at);
    }

    /**
     * It never asks back.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function unconfirmedCall(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        return null;
    }

    /**
     * It never asks back.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function unsignedCall(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        return null;
    }

    /**
     * The fake reads the id each call's body carries, the same each time the company sends that call.
     */
    #[\Override]
    protected function namesItsCalls(): bool
    {
        return true;
    }

    /**
     * What its company holds, which processing a call leaves as it was: the reports are in its answer.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     */
    #[\Override]
    protected function effects(WebhookReceiver $receiver): string
    {
        return serialize($this->provider);
    }

    /**
     * The body of a call reporting a charge that succeeded.
     *
     * @param  string  $record  The charge's id at the company.
     * @param  string  $callId  The call's own id.
     */
    private function body(string $record, string $callId): string
    {
        return FakePaymentPlugin::chargeCallBody($callId, new PaymentCharge('charge-of-'.$record, $record, PaymentOutcome::Succeeded, null, new Money(1800, 'USD'), new \DateTimeImmutable('@1799999990')));
    }

    /**
     * Its company signs its calls, so a call is proven at the door.
     */
    #[\Override]
    protected function provesByAskingBack(): bool
    {
        return false;
    }

    /**
     * The details of the card its calls carry, which are never kept.
     *
     * @return list<string>
     */
    #[\Override]
    protected function neverKept(): array
    {
        return FakePaymentPlugin::neverKept();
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
     * It asks nobody back.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function callNamingAnotherAddress(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        return null;
    }

    /**
     * The host of each request it made of its company.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     * @return list<string>
     */
    #[\Override]
    protected function senderRequests(WebhookReceiver $receiver): array
    {
        return $this->provider->askedOf;
    }

    /**
     * It asks nobody back.
     *
     * @return list<string>
     */
    #[\Override]
    protected function senderHosts(): array
    {
        return [];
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
     * Its company signs every call, so it never asks back, as a manifest of a plugin over it would say.
     */
    #[\Override]
    protected function verifiesWithSender(): bool
    {
        return false;
    }

    /**
     * Its company is never asked back, so it is never made to fail when asked.
     *
     * @param  bool  $unreachable  Unused.
     */
    #[\Override]
    protected function failSender(bool $unreachable): void
    {
        $this->fail('A company that signs its calls is never asked back, so it is never made to fail when asked.');
    }

    /**
     * Its company signs every call, and one whose signature does not verify is refused at the door.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function badlySignedCallToAskBack(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        return null;
    }
}
