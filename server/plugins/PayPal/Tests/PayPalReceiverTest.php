<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\WebhookReceiverAbility;
use App\Enums\Integrations\WebhookVerificationStatus;
use App\Support\Integrations\PluginManifest;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use Plugins\PayPal\PayPalSettings;
use Tests\Support\Integrations\Conformance\WebhookReceiverConformance;

/**
 * The PayPal plugin's incoming calls pass the webhook receiver's conformance suite (docs/design.md
 * INT-5, INT-9, SEC-26, R205) against PayPal as recorded. Its two types of call each have their place: a
 * signed notification, about a capture, is the genuine call proven at the door and named by PayPal's own
 * id for it, and forged, replayed late or changed on the way it is refused; a legacy notification, about a
 * subscription, carries no proof and is the call asked back, proven when PayPal confirms it and refused
 * when PayPal does not. Processing only reads back from PayPal what a signed notification names, and
 * writes nothing, so a call processed twice changes nothing more.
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
     * Its sender fails the next asking back as the suite asks it to.
     */
    public function test_its_sender_fails_the_next_asking_back_as_the_suite_asks_it_to(): void
    {
        $at = new \DateTimeImmutable('@1800000000');
        $plugin = $this->harness->plugin();
        $this->assertTrue($this->verifiesWithSender());

        $answers = [];
        foreach ([true, false] as $unreachable) {
            $call = $this->unsignedCall('I-3XV47BD5TPRA', 'call-failing-'.($unreachable ? 'unreachable' : 'unavailable'), $at);
            $this->failSender($unreachable);
            try {
                $answers[] = $plugin->verifyWithSender($call);
            } catch (PluginTimedOut) {
                $answers[] = 'timedOut';
            }
            $answers[] = $plugin->verifyWithSender($call);
        }

        $this->assertSame('timedOut', $answers[0], 'Out of reach is a time out, which the guard answers as unavailable.');
        $this->assertInstanceOf(Refusal::class, $answers[2]);
        $this->assertSame(RefusalCode::Unavailable, $answers[2]->code, 'A 503 is unavailable, never refused.');
        foreach ([$answers[1], $answers[3]] as $after) {
            $this->assertInstanceOf(WebhookVerification::class, $after, 'Only the next asking back fails.');
            $this->assertSame(WebhookVerificationStatus::Verified, $after->status);
        }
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
    protected function genuineCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $event = self::event($record, $callId);
        $this->harness->paypal->shows('capture', $event['resource']);

        return PayPalHarness::signed(PayPalHarness::withCardAsSent($event), $at->modify('-3 seconds'), $at);
    }

    /**
     * The call with a signature made by someone without PayPal's key.
     *
     * @param  string  $record  The capture's id.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function forgedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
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
    protected function staleCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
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
    protected function tamperedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $signed = $this->genuineCall($record, $callId, $at);

        return new IncomingWebhook(str_replace('"18.00"', '"1.00"', $signed->body), $signed->contentType, $signed->headers, $at);
    }

    /**
     * A legacy notification about a subscription that PayPal never sent, so it does not confirm it.
     *
     * @param  string  $record  The subscription's id.
     * @param  string  $callId  An id of the call's own.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function unconfirmedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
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
    protected function unsignedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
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
     * What processing could have changed: what was asked of PayPal that acts, which is neither a read nor
     * the access token a first read asks for, and the plugin's own store.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     */
    #[\Override]
    protected function effects(WebhookReceiver $receiver): string
    {
        $acting = array_filter($this->harness->paypal->requests(), static fn (Request $request): bool => $request->method() !== 'GET' && ! str_ends_with($request->url(), '/v1/oauth2/token'));

        return count($acting).' '.serialize($this->harness->store);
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
    protected function signedCallToAskBack(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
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
    protected function callNamingAnotherAddress(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $body = self::legacyBody($record, $callId).'&notify_url='.rawurlencode('https://elsewhere.example.test/ipn');
        $this->harness->paypal->sends($body);

        return PayPalHarness::legacy($body, $at);
    }

    /**
     * Whether its manifest declares that it asks back, read from the manifest.
     */
    #[\Override]
    protected function verifiesWithSender(): bool
    {
        $manifest = PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'PayPal');

        return in_array(WebhookReceiverAbility::VerifiesWithSender, $manifest->abilities, true);
    }

    /**
     * PayPal's confirmation address fails the next legacy notification sent back to it: out of reach
     * when true, an answer of status 503 when false.
     *
     * @param  bool  $unreachable  Whether it cannot be reached.
     */
    #[\Override]
    protected function failSender(bool $unreachable): void
    {
        $this->harness->paypal->failNextConfirmation($unreachable);
    }

    /**
     * PayPal has no call that is signed and still to be asked back, so none whose signature does not
     * verify.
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
     * Its manifest keeps the signature's header, by which a signed notification is told from a legacy
     * one once it is stored.
     *
     * @return list<string>
     */
    #[\Override]
    protected function keptHeaders(): array
    {
        return PayPalHarness::KEPT_HEADERS;
    }
}
