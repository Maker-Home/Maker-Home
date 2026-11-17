<?php

declare(strict_types=1);

namespace Plugins\PayPal;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\ProcessedCall;
use App\Enums\Integrations\PaymentReportType;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * A signed notification is a prompt (docs/design.md INT-16, R649). PayPal's signature covers the
 * transmission's id, its time, the webhook's id and only a checksum (CRC32) of the body, and a body
 * rewritten to the same checksum passes it. So nothing the body says is reported: it names the thing it is
 * about, and the plugin reads that thing from PayPal with its own credentials and reports what PayPal
 * answers, by the same reading a resource in a notification is read by ({@see SignedNotice::reportOf()}).
 *
 * A capture's notification reads the capture (`GET /v2/payments/captures/{id}`), a refund's the refund
 * (`GET /v2/payments/refunds/{id}`), a dispute's the dispute (`GET /v1/customer/disputes/{id}`): the
 * amounts, the state and the moment reported are PayPal's. A removed saved account's reads the payment
 * token (`GET /v3/vault/payment-tokens/{id}`), which PayPal answers as not found once it is deleted; the
 * moment reported is when the notification arrived, since PayPal keeps none for a token it no longer has.
 *
 * Where PayPal answers that there is no such capture, refund or dispute, or still holds the saved account,
 * nothing is reported, the call is processed, and an error is logged, which alerts an admin: the
 * notification was signed by PayPal and says what PayPal does not, so its body was rewritten. Where PayPal
 * cannot be asked, or answers otherwise, the call is refused as unavailable or throws, so it is not
 * processed: it fails and holds the calls about its record until an admin replays it, as any call that
 * fails does, and nothing of it is acted on meanwhile.
 */
final readonly class SignedNoticeReadBack
{
    /**
     * @param  PayPalApi  $api  Reads from PayPal.
     * @param  LoggerInterface  $log  The plugin's log.
     */
    public function __construct(
        private PayPalApi $api,
        private LoggerInterface $log,
    ) {}

    /**
     * What a notification reports, read back from PayPal.
     *
     * @param  SignedNotice  $notice  The notification, as its body reads.
     * @param  PayPalSettings  $settings  The settings.
     * @param  \DateTimeImmutable  $arrivedAt  When the call arrived.
     * @return ProcessedCall|Refusal A refusal with code `unavailable` when PayPal cannot be asked now, or
     *                               did not answer as its documentation gives.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When an answer is cut off past the size limit.
     * @throws PluginNonsense When PayPal's answer is not of its documented shape, or is not the thing asked for.
     */
    public function process(SignedNotice $notice, PayPalSettings $settings, \DateTimeImmutable $arrivedAt): ProcessedCall|Refusal
    {
        $said = $notice->report;
        if ($said === null) {
            return new ProcessedCall($notice->summary);
        }
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $read = match ($said->type) {
            PaymentReportType::Charge => $this->read($notice, $said, $this->api->getCapture($settings, $said->companyReference), 'id', 'reading a capture'),
            PaymentReportType::Refund => $this->read($notice, $said, $this->api->getRefund($settings, $said->companyReference), 'id', 'reading a refund'),
            PaymentReportType::Dispute => $this->read($notice, $said, $this->api->getDispute($settings, $said->companyReference), 'dispute_id', 'reading a dispute'),
            PaymentReportType::MethodRemoved => $this->removed($said, $this->api->getPaymentToken($settings, $said->companyReference), $arrivedAt),
            PaymentReportType::MethodUpdated => throw new \LogicException('A signed notification never reports a method updated.'),
        };
        if ($read instanceof Refusal) {
            return $read;
        }
        if ($read === null) {
            $this->log->error('A signed PayPal notification reports what PayPal does not show, so its body was changed and it reports nothing', ['type' => $said->type->value]);

            return new ProcessedCall("PayPal's {$notice->type} notification names a {$said->type->value} PayPal does not show, so it reports nothing.");
        }

        return new ProcessedCall("PayPal's {$notice->type} notification reports a {$read->type->value}, as PayPal shows it.", [$read]);
    }

    /**
     * The report of a capture, a refund or a dispute, made from PayPal's own answer to a read of it.
     *
     * @param  SignedNotice  $notice  The notification.
     * @param  PaymentReport  $said  What its body says.
     * @param  PayPalAnswer|Refusal  $answer  PayPal's answer to the read.
     * @param  string  $idField  The field of the answer that holds the thing's id.
     * @param  string  $what  What was asked, for an admin.
     * @return PaymentReport|Refusal|null Null when PayPal shows no such thing.
     *
     * @throws PluginNonsense When the answer is not of its documented shape, or is of another thing.
     */
    private function read(SignedNotice $notice, PaymentReport $said, PayPalAnswer|Refusal $answer, string $idField, string $what): PaymentReport|Refusal|null
    {
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if ($answer->notFound()) {
            return null;
        }
        if (! $answer->succeeded()) {
            return $answer->unavailable($what);
        }
        if (PayPalValues::id($answer->body[$idField] ?? null) !== $said->companyReference) {
            throw new PluginNonsense("PayPal's answer to {$what} is of another one than was asked for.");
        }
        [, $report] = SignedNotice::reportOf($notice->type, $answer->body, SignedNotice::timeOf($answer->body) ?? $said->at);
        if ($report === null) {
            throw new PluginNonsense("PayPal's answer to {$what} does not report it.");
        }

        return $report;
    }

    /**
     * The report of a saved account removed, where PayPal no longer holds it.
     *
     * @param  PaymentReport  $said  What the notification's body says.
     * @param  PayPalAnswer|Refusal  $answer  PayPal's answer to a read of the payment token.
     * @param  \DateTimeImmutable  $arrivedAt  When the notification arrived.
     * @return PaymentReport|Refusal|null Null when PayPal still holds it.
     */
    private function removed(PaymentReport $said, PayPalAnswer|Refusal $answer, \DateTimeImmutable $arrivedAt): PaymentReport|Refusal|null
    {
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if ($answer->succeeded()) {
            return null;
        }
        if (! $answer->notFound()) {
            return $answer->unavailable('reading a saved account');
        }

        return new PaymentReport(PaymentReportType::MethodRemoved, $said->companyReference, $arrivedAt);
    }
}
