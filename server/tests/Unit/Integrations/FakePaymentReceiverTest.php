<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\ProviderSettings;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Enums\Integrations\PaymentOutcome;
use App\Support\Memberships\Money;
use Tests\Support\Integrations\Conformance\WebhookReceiverConformance;
use Tests\Support\Integrations\FakePaymentCompany;
use Tests\Support\Integrations\FakePaymentProvider;
use Tests\Support\Integrations\FakeWebhookReceiver;
use Tests\Support\Integrations\MemoryProviderStore;
use Tests\Support\Integrations\ProviderScript;
use Tests\Support\Integrations\RecordingPaymentReports;
use Tests\Support\Integrations\StoppedClock;

/**
 * The fake payment provider's incoming calls pass the webhook receiver's conformance suite
 * (docs/design.md INT-5, INT-9, SEC-26): what processing does to the core is the reports it takes, and the
 * core takes one report once, so a call processed twice has no further effect there.
 */
final class FakePaymentReceiverTest extends WebhookReceiverConformance
{
    /** The secret its calls are signed with. */
    private const string SECRET = 'fake-receiver-secret';

    private RecordingPaymentReports $reports;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->reports = new RecordingPaymentReports;
    }

    /**
     * The fake, receiving.
     */
    #[\Override]
    protected function receiver(): WebhookReceiver
    {
        return new FakePaymentProvider(
            new ProviderContext('FakePayments', new ProviderSettings([FakePaymentProvider::SECRET_SETTING => self::SECRET]), new MemoryProviderStore),
            new FakePaymentCompany,
            new ProviderScript,
            $this->reports,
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
    protected function genuineCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        $body = $this->body($record, $callId);

        return new IncomingCall($body, 'application/json', FakeWebhookReceiver::signatureHeaders(self::SECRET, $body, $at->getTimestamp()), $at);
    }

    /**
     * The call, signed with another secret.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function forgedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        $body = $this->body($record, $callId);

        return new IncomingCall($body, 'application/json', FakeWebhookReceiver::signatureHeaders('another-secret', $body, $at->getTimestamp()), $at);
    }

    /**
     * The call, signed an hour before it arrives.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function staleCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        $body = $this->body($record, $callId);

        return new IncomingCall($body, 'application/json', FakeWebhookReceiver::signatureHeaders(self::SECRET, $body, $at->getTimestamp() - 3600), $at);
    }

    /**
     * The call, with its body changed after it was signed.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function tamperedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        $signed = $this->genuineCall($record, $callId, $at);

        return new IncomingCall(str_replace('"amount":1800', '"amount":1', $signed->body), 'application/json', $signed->headers, $at);
    }

    /**
     * It never asks back.
     *
     * @param  string  $record  The charge's id.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function unconfirmedCall(string $record, string $callId, \DateTimeImmutable $at): ?IncomingCall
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
    protected function unsignedCall(string $record, string $callId, \DateTimeImmutable $at): ?IncomingCall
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
     * The reports the core took: each once, however often it was handed.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     */
    #[\Override]
    protected function effects(WebhookReceiver $receiver): string
    {
        return implode("\n", array_unique(array_map(static fn (PaymentReport $report): string => serialize($report), $this->reports->reports)));
    }

    /**
     * The body of a call reporting a charge that succeeded.
     *
     * @param  string  $record  The charge's id at the company.
     * @param  string  $callId  The call's own id.
     */
    private function body(string $record, string $callId): string
    {
        return FakePaymentProvider::chargeCallBody($callId, new PaymentCharge('charge-'.$record, $record, PaymentOutcome::Succeeded, null, new Money(1800, 'USD'), new \DateTimeImmutable('@1799999990')));
    }
}
