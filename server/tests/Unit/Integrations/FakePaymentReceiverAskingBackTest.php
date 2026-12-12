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
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Integrations\PluginScript;
use Tests\Support\Integrations\StoppedClock;

/**
 * The fake payment plugin, over a company that signs nothing, passes the webhook receiver's
 * conformance suite by asking back (docs/design.md INT-5, INT-9, SEC-26, PAY-54): every call is answered
 * ask back at the door, and asking the company for the call by its id proves the one it sent, however
 * long before it arrived, and refuses one it never sent and one whose body was changed. So the suite's path for a receiver that proves by asking back is proven on a fake.
 */
final class FakePaymentReceiverAskingBackTest extends WebhookReceiverConformance
{
    private FakePaymentGateway $provider;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = new FakePaymentGateway;
        $this->provider->signsCalls = false;
    }

    /**
     * The fake, receiving.
     */
    #[\Override]
    protected function receiver(): WebhookReceiver
    {
        return new FakePaymentPlugin(
            new PluginContext('FakePayments', new PluginSettings([]), new MemoryPluginStore),
            $this->provider,
            new PluginScript,
            new StoppedClock(new \DateTimeImmutable('@1800000000')),
        );
    }

    /**
     * A call reporting a charge, sent by the company as it arrives.
     *
     * @param  string  $record  The charge's id at the company.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function genuineCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return $this->sent($record, $callId, $at);
    }

    /**
     * A call made by someone else under an id the company never sent: anyone may post to the address.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function forgedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return new IncomingWebhook($this->body($record, $callId.'-forged', new \DateTimeImmutable('@1799999990')), 'application/json', [], $at);
    }

    /**
     * A call the company sent about a charge made a day before the call arrives: its own late retry.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function staleCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return $this->sent($record, $callId, $at, $at->modify('-1 day'));
    }

    /**
     * A call the company sent, with its amount changed afterwards.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function tamperedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $sent = $this->sent($record, $callId, $at);

        return new IncomingWebhook(str_replace('"amount":1800', '"amount":1', $sent->body), 'application/json', [], $at);
    }

    /**
     * A call under an id the company never sent, so asked back it does not confirm it.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function unconfirmedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return new IncomingWebhook($this->body($record, $callId, new \DateTimeImmutable('@1799999990')), 'application/json', [], $at);
    }

    /**
     * Every call of the company is unsigned: a genuine one is proven by asking.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function unsignedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return $this->genuineCall($record, $callId, $at);
    }

    /**
     * A call proven by asking back is named by its id, the same each time the company sends it.
     */
    #[\Override]
    protected function namesItsCalls(): bool
    {
        return true;
    }

    /**
     * Its company signs nothing, so every call is proven by asking the company back.
     */
    #[\Override]
    protected function provesByAskingBack(): bool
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
     * A call the company sends, about a charge made at a moment.
     *
     * @param  string  $record  The charge's id at the company.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     * @param  ?\DateTimeImmutable  $chargedAt  When the charge was made; just before the suite's calls arrive unless given.
     */
    private function sent(string $record, string $callId, \DateTimeImmutable $at, ?\DateTimeImmutable $chargedAt = null): IncomingWebhook
    {
        $body = $this->body($record, $callId, $chargedAt ?? new \DateTimeImmutable('@1799999990'));
        $this->provider->send($callId, $body);

        return new IncomingWebhook($body, 'application/json', [], $at);
    }

    /**
     * The body of a call reporting a charge that succeeded.
     *
     * @param  string  $record  The charge's id at the company.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $chargedAt  When the charge was made.
     */
    private function body(string $record, string $callId, \DateTimeImmutable $chargedAt): string
    {
        return FakePaymentPlugin::chargeCallBody($callId, new PaymentCharge('charge-of-'.$record, $record, PaymentOutcome::Succeeded, null, new Money(1800, 'USD'), $chargedAt));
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
     * A call the company sent that names an address of its own to be asked at.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function callNamingAnotherAddress(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $body = substr_replace($this->body($record, $callId, new \DateTimeImmutable('@1799999990')), '{"confirmAt":"https://elsewhere.example.test/confirm",', 0, 1);
        $this->provider->send($callId, $body);

        return new IncomingWebhook($body, 'application/json', [], $at);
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
     * Its company is asked at one host.
     *
     * @return list<string>
     */
    #[\Override]
    protected function senderHosts(): array
    {
        return [FakePaymentGateway::HOST];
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
     * Its company signs nothing, so it asks back, as a manifest of a plugin over it would say.
     */
    #[\Override]
    protected function verifiesWithSender(): bool
    {
        return true;
    }

    /**
     * Make the company fail the next asking back.
     *
     * @param  bool  $unreachable  Whether it cannot be reached, as against answering 503.
     */
    #[\Override]
    protected function failSender(bool $unreachable): void
    {
        $this->provider->senderFails = $unreachable;
    }

    /**
     * Its company signs nothing, so no call carries a signature at all.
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
