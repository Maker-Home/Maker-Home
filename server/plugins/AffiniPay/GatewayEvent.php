<?php

declare(strict_types=1);

namespace Plugins\AffiniPay;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PluginNonsense;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportType;
use App\Support\Integrations\PaymentFields;

/**
 * One event of the gateway, as it posts one to the account's events address and as `/v1/events/{id}`
 * answers it (its API reference, "Event Handling"): an `id`, a `type`, when it was `created`, and its
 * `data`, the record it is about as it then stood.
 *
 * The gateway signs nothing it posts, and its reference says anyone can post to that address, so an
 * event that arrives proves nothing by itself: it names the event, and the gateway is asked for that
 * event by its id ({@see AffiniPayPlugin::verifyWithSender()}). Of a call only the event's id and type are kept
 * ({@see KeptEvent}), and what is reported is worked out from the gateway's own copy alone
 * ({@see report()}), read again when the call is processed; the caller's copy is read at the door for the
 * record it names, and for nothing else.
 *
 * The events reported: `transaction.*` for a charge or a refund, by the transaction's own id and the
 * system's reference the plugin put in its `data`, at the transaction's own time, so reports of one
 * charge are ordered as it changed and never as its events arrived; `payment_method.updated`, the
 * gateway's account updater having changed a saved card, at the event's time. Every other event is taken
 * and reports nothing. Only what is about a payment this system made is reported (R363): a charge that
 * carries no reference of the system's, another application's on the shared account, reports nothing,
 * and a refund is reported only where the charge it names carries one, which the plugin reads from the
 * gateway ({@see refundOf()}). A hold never taken is no charge and reports nothing, and a charge taken
 * and then voided is reported as the refund its void is ({@see GatewayRecords::voidedRefund()}).
 */
final readonly class GatewayEvent
{
    /** The key of a transaction's `data` under which the plugin keeps the system's reference. */
    public const string REFERENCE_KEY = 'systemReference';

    /**
     * @param  string  $id  The event's id at the gateway.
     * @param  string  $type  Its type, such as transaction.completed.
     * @param  ?\DateTimeImmutable  $created  When it happened, by the gateway; null where it says no time.
     * @param  array<string, mixed>  $data  The record it is about.
     */
    private function __construct(
        public string $id,
        public string $type,
        public ?\DateTimeImmutable $created,
        public array $data,
    ) {}

    /**
     * Read an event from JSON; null when it is not one.
     *
     * @param  string  $json  The event as it came.
     */
    public static function fromJson(string $json): ?self
    {
        try {
            $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($decoded) ? self::fromArray($decoded) : null;
    }

    /**
     * Read an event the gateway answered; null when it is not one, its id and its type held to the forms
     * {@see KeptEvent} takes.
     *
     * @param  array<array-key, mixed>  $event  The event.
     */
    public static function fromArray(array $event): ?self
    {
        $named = KeptEvent::ofRecord($event);
        $data = $event['data'] ?? null;
        if ($named === null || ! is_array($data) || array_is_list($data) || GatewayRecords::text($data, 'id') === null) {
            return null;
        }

        /** @var array<string, mixed> $data A JSON object's keys are text. */
        return new self($named->id, $named->type, GatewayRecords::moment(is_string($event['created'] ?? null) ? $event['created'] : null), $data);
    }

    /**
     * The record its calls are ordered by: a charge's own id, for a charge and for each refund of it; a
     * saved card's id for an event about the card.
     */
    public function recordKey(): string
    {
        $chargeId = ($this->data['type'] ?? null) === 'REFUND' ? GatewayRecords::text($this->data, 'charge_id') : null;

        return $chargeId ?? (string) GatewayRecords::text($this->data, 'id');
    }

    /**
     * What it tells the core, or null for an event that tells it nothing: a charge the system did not
     * make, a hold never taken, or an event of another type. A refund is reported as it stands; whether
     * its charge is the system's is the plugin's to read first ({@see refundOf()}).
     *
     * @param  \DateTimeImmutable  $now  The time now, for an event that says no time.
     *
     * @throws PluginNonsense When the record it carries is not one its reference describes.
     */
    public function report(\DateTimeImmutable $now): ?PaymentReport
    {
        $at = $this->created ?? $now;
        if (str_starts_with($this->type, 'transaction.')) {
            $type = $this->data['type'] ?? null;
            $reference = $this->systemReference();
            if ($type === 'CHARGE') {
                if ($reference === null) {
                    return null;
                }
                $voided = GatewayRecords::voidedRefund($this->data, $now);
                if ($voided !== null) {
                    return new PaymentReport(PaymentReportType::Refund, $voided['id'], $voided['at'], null, $voided['chargeId'], PaymentOutcome::Succeeded, null, $voided['amount']);
                }
                $charge = GatewayRecords::standing($this->data, 'CHARGE', $now);
                if (! $charge['captured']) {
                    return null;
                }

                return new PaymentReport(PaymentReportType::Charge, $charge['id'], $charge['at'], $reference, null, $charge['outcome'], $charge['reason'], $charge['amount']);
            }
            if ($type === 'REFUND') {
                $refund = GatewayRecords::standing($this->data, 'REFUND', $now);
                $chargeId = GatewayRecords::text($this->data, 'charge_id');
                if ($chargeId === null) {
                    throw new PluginNonsense('A refund the gateway reported names no charge.');
                }

                return new PaymentReport(PaymentReportType::Refund, $refund['id'], $refund['at'], $reference, $chargeId, $refund['outcome'], $refund['reason'], $refund['amount']);
            }

            return null;
        }
        if ($this->type === 'payment_method.updated' && ($this->data['type'] ?? 'card') === 'card') {
            $method = GatewayRecords::savedMethod($this->data);

            return new PaymentReport(PaymentReportType::MethodUpdated, $method->token, $at, method: $method);
        }

        return null;
    }

    /**
     * The charge a refund event's refund gives back from, by the gateway's id for it; null for an event
     * about anything else.
     */
    public function refundOf(): ?string
    {
        return str_starts_with($this->type, 'transaction.') && ($this->data['type'] ?? null) === 'REFUND' ? GatewayRecords::text($this->data, 'charge_id') : null;
    }

    /**
     * Whether a transaction carries the system's reference the plugin put in its `data`: whether this
     * system made it.
     *
     * @param  array<array-key, mixed>  $transaction  The transaction, as the gateway answers it.
     */
    public static function isTheSystems(array $transaction): bool
    {
        return self::referenceIn($transaction) !== null;
    }

    /**
     * The system's reference the plugin put in a transaction's `data`, when it is one.
     */
    private function systemReference(): ?string
    {
        return self::referenceIn($this->data);
    }

    /**
     * The system's reference the plugin put in a transaction's `data`, when it is one.
     *
     * @param  array<array-key, mixed>  $transaction  The transaction.
     */
    private static function referenceIn(array $transaction): ?string
    {
        $kept = $transaction['data'] ?? null;
        $reference = is_array($kept) ? ($kept[self::REFERENCE_KEY] ?? null) : null;

        return is_string($reference) && PaymentFields::isReference($reference) ? $reference : null;
    }
}
