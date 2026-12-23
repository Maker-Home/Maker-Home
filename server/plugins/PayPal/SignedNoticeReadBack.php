<?php

declare(strict_types=1);

namespace Plugins\PayPal;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\WebhookResult;
use App\Enums\Integrations\PaymentReportType;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * Reads back from PayPal the thing a signed notification names, and reports what PayPal answers, since a
 * signed notification is a prompt (INT-16).
 *
 * PayPal's signature covers the transmission's id, its time, the webhook's id and only a checksum (CRC32)
 * of the body, and a body rewritten to the same checksum passes it. So nothing the body says is reported:
 * it names the thing it is about, and the plugin reads that thing from PayPal with its own credentials
 * and reports what PayPal answers, by the same reading a resource in a notification is read by
 * ({@see SignedNotice::reportOf()}). Where PayPal answers that there is no such capture, refund or
 * dispute, or still holds the saved account, nothing is reported, the call is processed, and an error is
 * logged, which alerts an admin: the notification was signed by PayPal and says what PayPal does not, so
 * its body was rewritten. So is an answer of PayPal's of the thing asked for that its reading cannot
 * take, such as a dispute resolved with an outcome the plugin does not map: replayed, it would be read
 * the same way again. Where the read cannot be made (the settings are not complete, PayPal gives no
 * access token, is out of reach, or answers with an error), the call throws a fault, which is recorded
 * for an admin to see: the call fails and holds the calls about its record until an admin replays it, and
 * nothing of it is acted on meanwhile. An answer of another thing than was asked for is the plugin's
 * nonsense, a fault too.
 */
final readonly class SignedNoticeReadBack
{
    /** The error a notification is logged with when what it says is not what PayPal shows. */
    public const string NOT_SHOWN = 'A signed PayPal notification reports what PayPal does not show, so its body was changed and it reports nothing';

    /** The error a notification is logged with when PayPal's answer for its thing cannot be read. */
    public const string NOT_READ = 'PayPal answered a read of what a signed notification names in a way the plugin cannot read, so it reports nothing';

    /**
     * @param  PayPalApi  $api  Reads from PayPal.
     * @param  LoggerInterface  $log  The plugin's log.
     */
    public function __construct(
        private PayPalApi $api,
        private LoggerInterface $log,
    ) {}

    /**
     * What a notification reports, read back from PayPal. A capture's notification reads the capture
     * (`GET /v2/payments/captures/{id}`), a refund's the refund (`GET /v2/payments/refunds/{id}`), a
     * dispute's the dispute (`GET /v1/customer/disputes/{id}`): the amounts, the state and the moment
     * reported are PayPal's, and where PayPal's answer gives no moment it is when the call arrived, never
     * the body's. A removed saved account's reads the payment token (`GET /v3/vault/payment-tokens/{id}`),
     * which PayPal answers as not found once it is deleted; the moment reported is when the notification
     * arrived, since PayPal keeps none for a token it does not hold.
     *
     * @param  SignedNotice  $notice  The notification, as its body reads.
     * @param  PayPalSettings  $settings  The settings.
     * @param  \DateTimeImmutable  $arrivedAt  When the call arrived.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When the read cannot be made: the settings are not complete, PayPal gives no
     *                       access token or answers with an error, or its answer is cut off past the size limit.
     * @throws PluginNonsense When PayPal's answer is of another thing than was asked for.
     */
    public function process(SignedNotice $notice, PayPalSettings $settings, \DateTimeImmutable $arrivedAt): WebhookResult
    {
        $said = $notice->report;
        if ($said === null) {
            return new WebhookResult($notice->summary);
        }
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            throw self::unread($refused);
        }
        $read = match ($said->type) {
            PaymentReportType::Charge => $this->read($notice, $said, $this->api->getCapture($settings, $said->providerReference), 'id', 'reading a capture', $arrivedAt),
            PaymentReportType::Refund => $this->read($notice, $said, $this->api->getRefund($settings, $said->providerReference), 'id', 'reading a refund', $arrivedAt),
            PaymentReportType::Dispute => $this->read($notice, $said, $this->api->getDispute($settings, $said->providerReference), 'dispute_id', 'reading a dispute', $arrivedAt),
            PaymentReportType::MethodRemoved => $this->removed($said, $this->api->getPaymentToken($settings, $said->providerReference), $arrivedAt),
            PaymentReportType::MethodUpdated => throw new \LogicException('A signed notification never reports a method updated.'),
        };
        if ($read === false) {
            $this->log->error(self::NOT_READ, ['type' => $said->type->value]);

            return new WebhookResult("PayPal's {$notice->type} notification names a {$said->type->value} PayPal shows in a way the plugin cannot read, so it reports nothing.");
        }
        if ($read === null) {
            $this->log->error(self::NOT_SHOWN, ['type' => $said->type->value]);

            return new WebhookResult("PayPal's {$notice->type} notification names a {$said->type->value} PayPal does not show, so it reports nothing.");
        }

        return new WebhookResult("PayPal's {$notice->type} notification reports a {$read->type->value}, as PayPal shows it.", [$read]);
    }

    /**
     * The report of a capture, a refund or a dispute, made from PayPal's own answer to a read of it.
     *
     * @param  SignedNotice  $notice  The notification.
     * @param  PaymentReport  $said  What its body says.
     * @param  PayPalResponse|Refusal  $response  PayPal's answer to the read.
     * @param  string  $idField  The field of the answer that holds the thing's id.
     * @param  string  $what  What was asked, for an admin.
     * @param  \DateTimeImmutable  $arrivedAt  When the call arrived, for an answer that gives no moment.
     * @return PaymentReport|false|null Null when PayPal shows no such thing; false when its answer of it
     *                                  cannot be read as the thing's documented shape.
     *
     * @throws PluginFailure When the read could not be made.
     * @throws PluginNonsense When the answer is of another thing than was asked for.
     */
    private function read(SignedNotice $notice, PaymentReport $said, PayPalResponse|Refusal $response, string $idField, string $what, \DateTimeImmutable $arrivedAt): PaymentReport|false|null
    {
        $response = self::readResponse($response, $what);
        if ($response->notFound()) {
            return null;
        }
        if (PayPalValues::id($response->body[$idField] ?? null) !== $said->providerReference) {
            throw new PluginNonsense("PayPal's answer to {$what} is of another one than was asked for.");
        }
        try {
            [, $report] = SignedNotice::reportOf($notice->type, $response->body, SignedNotice::timeOf($response->body) ?? $arrivedAt);
        } catch (PluginNonsense) {
            return false;
        }

        return $report ?? false;
    }

    /**
     * The report of a saved account removed, which PayPal does not hold.
     *
     * @param  PaymentReport  $said  What the notification's body says.
     * @param  PayPalResponse|Refusal  $response  PayPal's answer to a read of the payment token.
     * @param  \DateTimeImmutable  $arrivedAt  When the notification arrived.
     * @return ?PaymentReport Null when PayPal still holds it.
     *
     * @throws PluginFailure When the read could not be made.
     */
    private function removed(PaymentReport $said, PayPalResponse|Refusal $response, \DateTimeImmutable $arrivedAt): ?PaymentReport
    {
        if ($response instanceof PayPalResponse && $response->notFound()) {
            return new PaymentReport(PaymentReportType::MethodRemoved, $said->providerReference, $arrivedAt);
        }
        self::readResponse($response, 'reading a saved account');

        return null;
    }

    /**
     * PayPal's answer to a read, where it answered the read: a success, or its own not found.
     *
     * @param  PayPalResponse|Refusal  $response  The answer.
     * @param  string  $what  What was asked, for an admin.
     *
     * @throws PluginFailure When the read could not be made: no access token, or any other answer.
     */
    private static function readResponse(PayPalResponse|Refusal $response, string $what): PayPalResponse
    {
        if ($response instanceof Refusal) {
            throw self::unread($response);
        }
        if (! $response->succeeded() && ! $response->notFound()) {
            throw self::unread($response->unavailable($what));
        }

        return $response;
    }

    /**
     * The fault of a read that could not be made, in the words of its refusal, which carry no id.
     *
     * @param  Refusal  $why  Why it could not be made.
     */
    private static function unread(Refusal $why): PluginFailure
    {
        return new PluginFailure('A signed notification could not be read back from PayPal, so it is not processed until it is replayed: '.$why->message);
    }
}
