<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\WebhookReceiver;
use Illuminate\Http\Client\Request;
use Plugins\PayPal\PayPalSettings;
use Tests\Support\Integrations\Conformance\WebhookReceiverConformance;

/**
 * The PayPal plugin's incoming calls pass the webhook receiver's conformance suite (docs/design.md
 * INT-5, INT-9, SEC-26, R205) against PayPal as recorded. Its two kinds of call each have their place: a
 * signed notification, about a capture, is the genuine call proven at the door and named by PayPal's own
 * id for it, and forged, replayed late or changed on the way it is refused; a legacy notification, about a
 * subscription, carries no proof and is the call asked back, proven when PayPal confirms it and refused
 * when PayPal does not. Processing asks nobody and writes nothing, so a call processed twice changes
 * nothing more.
 */
final class PayPalReceiverTest extends WebhookReceiverConformance
{
    private PayPalHarness $harness;

    /**
     * Everything a test is given, fresh.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new PayPalHarness;
    }

    /**
     * The plugin, over the test's own recorded PayPal.
     */
    #[\Override]
    protected function receiver(): WebhookReceiver
    {
        return $this->harness->plugin();
    }

    /**
     * A capture's completion, signed by PayPal a few seconds before it arrives; the record is the capture.
     *
     * @param  string  $record  The capture's id.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function genuineCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        return PayPalHarness::signed(PayPalHarness::withCardAsSent(self::event($record, $callId)), $at->modify('-3 seconds'), $at);
    }

    /**
     * The call with a signature made by someone without PayPal's key.
     *
     * @param  string  $record  The capture's id.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function forgedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        return PayPalHarness::signed(self::event($record, $callId), $at->modify('-3 seconds'), $at, ['paypal-transmission-sig' => base64_encode(random_bytes(256))]);
    }

    /**
     * The call as PayPal signed it four days before it arrives, past the three days PayPal retries over.
     *
     * @param  string  $record  The capture's id.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function staleCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        return PayPalHarness::signed(self::event($record, $callId), $at->modify('-4 days'), $at);
    }

    /**
     * The call with its amount changed after PayPal signed it.
     *
     * @param  string  $record  The capture's id.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function tamperedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        $signed = $this->genuineCall($record, $callId, $at);

        return new IncomingCall(str_replace('"18.00"', '"1.00"', $signed->body), $signed->contentType, $signed->headers, $at);
    }

    /**
     * A legacy notification about a subscription that PayPal never sent, so it does not confirm it.
     *
     * @param  string  $record  The subscription's id.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function unconfirmedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        return PayPalHarness::legacy(self::legacyBody($record, $callId), $at);
    }

    /**
     * A legacy notification about a subscription, as PayPal sends it, which PayPal then confirms.
     *
     * @param  string  $record  The subscription's id.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function unsignedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        $body = self::legacyBody($record, $callId);
        $this->harness->paypal->sends($body);

        return PayPalHarness::legacy($body, $at);
    }

    /**
     * It reads PayPal's own id for a signed notification, the same each time PayPal sends it.
     */
    #[\Override]
    protected function namesItsCalls(): bool
    {
        return true;
    }

    /**
     * What processing could have changed: what was asked of PayPal, and the plugin's own store.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     */
    #[\Override]
    protected function effects(WebhookReceiver $receiver): string
    {
        return count($this->harness->paypal->requests()).' '.serialize($this->harness->store);
    }

    /**
     * A capture's completion as PayPal's webhooks write it, its event's id made from the call's own.
     *
     * @param  string  $record  The capture's id.
     * @param  string  $callId  An id of the call's own.
     * @return array<string, mixed>
     */
    private static function event(string $record, string $callId): array
    {
        return PayPalHarness::captureEvent('WH-'.strtoupper(substr(hash('sha256', $callId), 0, 20)), 'PAYMENT.CAPTURE.COMPLETED', $record, 'COMPLETED', null);
    }

    /**
     * A legacy notification of a subscription's payment, its payment's id made from the call's own.
     *
     * @param  string  $subscription  The subscription's id.
     * @param  string  $callId  An id of the call's own.
     */
    private static function legacyBody(string $subscription, string $callId): string
    {
        return PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment(['subscr_id' => $subscription, 'txn_id' => strtoupper(substr(hash('sha256', $callId), 0, 17))]));
    }

    /**
     * A signed notification is proven at the door; only the older unsigned notice is asked back, which the suite's cases of an unsigned call reach.
     */
    #[\Override]
    protected function provesByAskingBack(): bool
    {
        return false;
    }

    /**
     * The details of the card its genuine notification carries, which are never kept.
     *
     * @return list<string>
     */
    #[\Override]
    protected function neverKept(): array
    {
        return PayPalHarness::neverKept();
    }

    /**
     * PayPal has no call that is signed and still to be asked back.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function signedCallToAskBack(string $record, string $callId, \DateTimeImmutable $at): ?IncomingCall
    {
        return null;
    }

    /**
     * A legacy notification PayPal confirms that names an address of another host of its own.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function callNamingAnotherAddress(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        $body = self::legacyBody($record, $callId).'&notify_url='.rawurlencode('https://elsewhere.example.test/ipn');
        $this->harness->paypal->sends($body);

        return PayPalHarness::legacy($body, $at);
    }

    /**
     * The host of each request made of PayPal.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     * @return list<string>
     */
    #[\Override]
    protected function senderRequests(WebhookReceiver $receiver): array
    {
        return array_map(static fn (Request $request): string => (string) parse_url($request->url(), PHP_URL_HOST), $this->harness->paypal->requests());
    }

    /**
     * The confirmation addresses its settings choose between.
     *
     * @return list<string>
     */
    #[\Override]
    protected function senderHosts(): array
    {
        return array_values(array_map(static fn (string $address): string => (string) parse_url($address, PHP_URL_HOST), PayPalSettings::LEGACY_CONFIRMATION));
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
}
