<?php

declare(strict_types=1);

namespace Plugins\PayPal;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PluginCache;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * Proves a signed notification PayPal posted to the plugin's webhook, offline, as PayPal documents it
 * (SEC-26).
 *
 * The call carries `PAYPAL-TRANSMISSION-ID`, `PAYPAL-TRANSMISSION-TIME`, `PAYPAL-TRANSMISSION-SIG`,
 * `PAYPAL-AUTH-ALGO` and `PAYPAL-CERT-URL`, and the signature is SHA-256 with RSA, by the key of the
 * certificate the last names, over `<transmission id>|<transmission time>|<webhook id>|<CRC32 of the body
 * as it arrived, in decimal>`. The webhook's id is the one in the settings, so a notification signed for
 * another webhook does not verify. A transmission more than {@see WINDOW_SECONDS} from the call's
 * arrival, either way, is refused: PayPal's webhooks page says it sends a notification again up to 25
 * times over three days, and does not say whether a retry carries a new transmission time, which is to
 * confirm, so the window is those three days whichever it does (SEC-26). A recorded call played again
 * inside it is stopped by its event's id, which is kept as the sender's id for the call longer than any
 * retry (INT-9). The certificate's address is never fetched as the call names it: its id alone is taken
 * from it, when the address is exactly `https://<the environment's certificate host>/v1/notifications/certs/<id>`,
 * and the certificate is fetched from that fixed host, which the environment in the settings names
 * ({@see certificate()}). A call naming the certificate host of PayPal's other environment is not
 * answered as a forgery: the environment in the settings may be out of date, so it cannot be proven now,
 * PayPal sends it again, and an error says so, at most once in {@see HOST_ERROR_EVERY_SECONDS} by a
 * claim, so an admin looks (SEC-26). Any other address, on a host of PayPal's or not, is refused and
 * counted as any forged call is.
 */
final readonly class SignedNoticeProof
{
    /** How far the transmission time may be from the call's arrival, either way, in seconds: three days. */
    public const int WINDOW_SECONDS = 259_200;

    /** The fewest seconds between two fetches of a certificate, and how long an id that gave none is remembered. */
    public const int FETCH_EVERY_SECONDS = 60;

    /** The fewest seconds between two errors about a call naming the other environment's certificate host. */
    public const int HOST_ERROR_EVERY_SECONDS = 3_600;

    /** The one algorithm PayPal signs with. */
    public const string ALGORITHM = 'SHA256withRSA';

    /** What a certificate's address looks like, with its host and its id. */
    private const string CERTIFICATE_URL = '#^https://([a-z0-9.-]{1,100})/v1/notifications/certs/(CERT-[A-Za-z0-9-]{1,100})$#';

    /** How long a certificate fetched is kept, in seconds, from its fetch or from the last call it verified: half a day. */
    public const int KEPT_SECONDS = 43_200;

    /**
     * How long an id whose certificate verified a call is remembered as one, in seconds, from the last
     * call it verified: a day, the longest the plugin's memory keeps a value, and longer than the
     * certificate itself is kept.
     */
    public const int VERIFIED_SECONDS = 86_400;

    /** The largest certificate taken. */
    private const int CERTIFICATE_MAX_BYTES = 65_536;

    /** What a PEM certificate looks like, checked before it is read. */
    private const string PEM = '/^\s*-----BEGIN CERTIFICATE-----\r?\n[A-Za-z0-9+\/=\r\n]+-----END CERTIFICATE-----\s*$/';

    /**
     * @param  PayPalApi  $api  Fetches a certificate.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private PayPalApi $api,
        private LoggerInterface $log,
    ) {}

    /**
     * Whether a call carries PayPal's signature at all, so it is to be proven here.
     *
     * @param  IncomingWebhook  $call  The call.
     */
    public static function isSigned(IncomingWebhook $call): bool
    {
        return $call->header('PAYPAL-TRANSMISSION-SIG') !== null;
    }

    /**
     * Prove a call as it arrived.
     *
     * @param  IncomingWebhook  $call  The call, with its headers.
     * @param  PayPalSettings  $settings  The environment and the webhook's id.
     * @param  PluginCache  $kept  The plugin's memory, where a certificate is kept.
     * @return true|WebhookVerification|Refusal True when it is PayPal's; a refused proof saying why; a refusal with
     *                                          code `unavailable` when it cannot be told now.
     *
     * @throws PluginTimedOut When the certificate cannot be fetched in time.
     * @throws PluginFailure When the certificate's answer is cut off past the size limit.
     */
    public function prove(IncomingWebhook $call, PayPalSettings $settings, PluginCache $kept): true|WebhookVerification|Refusal
    {
        $missing = $settings->signedRefusal();
        if ($missing !== null) {
            return new Refusal(RefusalCode::Unavailable, $missing, 'The plugin cannot prove a call until its settings are complete.');
        }
        $id = $call->header('PAYPAL-TRANSMISSION-ID');
        $time = $call->header('PAYPAL-TRANSMISSION-TIME');
        $signature = $call->header('PAYPAL-TRANSMISSION-SIG');
        $url = $call->header('PAYPAL-CERT-URL');
        if ($id === null || $time === null || $signature === null || $url === null || $call->header('PAYPAL-AUTH-ALGO') !== self::ALGORITHM) {
            return WebhookVerification::refused('The call does not carry PayPal\'s signature with its transmission and certificate.');
        }
        if (preg_match('/^[A-Za-z0-9-]{1,100}$/', $id) !== 1) {
            return WebhookVerification::refused('The call\'s transmission id is not of PayPal\'s form.');
        }
        $sent = PayPalValues::time($time);
        if ($sent === null || abs($call->receivedAt->getTimestamp() - $sent->getTimestamp()) > self::WINDOW_SECONDS) {
            return WebhookVerification::refused('The call was not sent recently.');
        }
        $decoded = base64_decode($signature, true);
        if ($decoded === false || $decoded === '') {
            return WebhookVerification::refused('The call\'s signature is not base64.');
        }
        if (preg_match(self::CERTIFICATE_URL, $url, $parts) !== 1) {
            return WebhookVerification::refused('The call names a certificate that is not one of PayPal\'s.');
        }
        if ($parts[1] !== $settings->certificateHost()) {
            if ($parts[1] === $settings->otherCertificateHost()) {
                if ($kept->claim('certificateHostError', self::HOST_ERROR_EVERY_SECONDS)) {
                    $this->log->error('A PayPal notification names its certificate on the host of PayPal\'s other environment', ['host' => $parts[1], 'environment' => $settings->environment]);
                }

                return new Refusal(RefusalCode::Unavailable, 'The notification names a certificate of PayPal\'s other environment than the one in the settings.', 'The plugin cannot prove the call now.');
            }

            return WebhookVerification::refused('The call names a certificate that is not one of PayPal\'s.');
        }
        $certificate = $this->certificate($parts[2], $settings, $kept);
        if ($certificate instanceof Refusal) {
            return $certificate;
        }
        $signed = $id.'|'.$time.'|'.$settings->webhookId.'|'.sprintf('%u', crc32($call->body));
        try {
            $verified = openssl_verify($signed, $decoded, $certificate, OPENSSL_ALGO_SHA256);
        } catch (\Throwable) {
            $verified = -1;
        }
        if ($verified !== 1) {
            return WebhookVerification::refused('The call\'s signature does not verify for the webhook in the settings.');
        }
        $key = self::key($parts[2], $settings);
        $kept->put($key, $certificate, self::KEPT_SECONDS);
        $kept->put('verified:'.$key, 'yes', self::VERIFIED_SECONDS);

        return true;
    }

    /**
     * The certificate of an id, kept or fetched from the environment's own host. One fetched, which is
     * public, is kept in the plugin's memory by its id, and is put again each time it verifies a call, so
     * it is kept for as long as PayPal goes on signing with it. What bounds the calls out is a claim, taken
     * at once and for every process before a fetch goes, which the transaction the call is stored in
     * neither delays nor undoes (SEC-45): one fetch at most in {@see FETCH_EVERY_SECONDS}, and an id that
     * gave no certificate is remembered for as long, so a stream of forged calls naming new ids makes no
     * call out each; meanwhile such a call cannot be proven now, and PayPal sends a genuine one again. An
     * id whose certificate has verified a call before is remembered for {@see VERIFIED_SECONDS} and has a
     * claim of its own, so forged calls naming ids never seen compete with nothing but a first fetch or a
     * new certificate, and never keep the certificate PayPal signs with from being fetched again (OPS-13).
     *
     * @param  string  $id  The certificate's id.
     * @param  PayPalSettings  $settings  The environment.
     * @param  PluginCache  $kept  The plugin's memory.
     * @return string|Refusal The certificate as PEM; a refusal with code `unavailable` when it could not be had.
     *
     * @throws PluginTimedOut When it cannot be fetched in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    private function certificate(string $id, PayPalSettings $settings, PluginCache $kept): string|Refusal
    {
        $key = self::key($id, $settings);
        $known = $kept->get($key);
        if ($known !== null) {
            return $known;
        }
        if ($kept->get('failed:'.$key) !== null) {
            return self::unavailable('PayPal answered with no certificate at this certificate\'s address a moment ago.');
        }
        // An id that verified before is fetched under a claim of its own, which no forged id can take.
        $claim = $kept->get('verified:'.$key) !== null ? 'fetch:'.$key : 'fetch:certificate';
        if (! $kept->claim($claim, self::FETCH_EVERY_SECONDS)) {
            return self::unavailable('A signing certificate was fetched from PayPal a moment ago, and another is not fetched yet.');
        }
        $answer = $this->api->certificate('https://'.$settings->certificateHost().'/v1/notifications/certs/'.$id);
        $body = $answer['body'];
        if ($answer['status'] !== 200 || strlen($body) > self::CERTIFICATE_MAX_BYTES || preg_match(self::PEM, $body) !== 1 || ! self::reads($body)) {
            $kept->put('failed:'.$key, 'none', self::FETCH_EVERY_SECONDS);

            return self::unavailable('PayPal did not answer with a certificate at its certificate\'s address.');
        }
        $kept->put($key, $body, self::KEPT_SECONDS);

        return $body;
    }

    /**
     * The key in the plugin's memory of a certificate's id, in the environment of the settings.
     *
     * @param  string  $id  The certificate's id.
     * @param  PayPalSettings  $settings  The environment.
     */
    private static function key(string $id, PayPalSettings $settings): string
    {
        return 'certificate:'.$settings->environment.':'.$id;
    }

    /**
     * The refusal of a certificate that could not be had now.
     *
     * @param  string  $why  Why, for an admin.
     */
    private static function unavailable(string $why): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $why, 'The signing certificate could not be fetched.');
    }

    /**
     * Whether a body reads as a certificate.
     *
     * @param  string  $body  The body.
     */
    private static function reads(string $body): bool
    {
        try {
            return @openssl_x509_read($body) !== false;
        } catch (\Throwable) {
            return false;
        }
    }
}
