<?php

declare(strict_types=1);

namespace Plugins\AffiniPay;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PluginNonsense;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportKind;
use App\Support\Integrations\PaymentFields;

/**
 * One event of the gateway, as it posts one to the account's events address and as `/v1/events/{id}`
 * answers it (its API reference, "Event Handling"): an `id`, a `type`, when it was `created`, and its
 * `data`, the record it is about as it then stood.
 *
 * The gateway signs nothing it posts, and its reference says anyone can post to that address, so an
 * event that arrives proves nothing by itself: it names the event, and the gateway is asked for that
 * event by its id ({@see AffiniPayPlugin::askBack()}). Its report is worked out from what it carries
 * ({@see report()}), the same way for the call and for the gateway's answer, so the two are compared by
 * what the core would be told.
 *
 * The events reported: `transaction.*` for a charge or a refund, by the transaction's own id and the
 * system's reference the plugin put in its `data`, at the transaction's own time, so reports of one
 * charge are ordered as it changed and never as its events arrived; `payment_method.updated`, the
 * gateway's account updater having changed a saved card, at the event's time. Every other event is taken
 * and reports nothing. A transaction this system did not make, a refund in the gateway's dashboard or
 * another application's charge, carries no reference of the system's and is reported with none, never
 * under a placeholder; and a charge taken and then voided is reported as the refund its void is
 * ({@see GatewayRecords::voidedRefund()}). Two copies of one event are the same when they say the same in
 * the same words ({@see sameAs()}), whether or not what they say can be reported.
 */
final readonly class GatewayEvent
{
    /** What an event's id looks like. */
    private const string ID = '/^[A-Za-z0-9_-]{1,100}$/';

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
     * Read an event the gateway answered; null when it is not one.
     *
     * @param  array<array-key, mixed>  $event  The event.
     */
    public static function fromArray(array $event): ?self
    {
        $id = $event['id'] ?? null;
        $type = $event['type'] ?? null;
        $data = $event['data'] ?? null;
        if (! is_string($id) || preg_match(self::ID, $id) !== 1 || ! is_string($type) || preg_match('/^[a-z_]+(\.[a-z_]+){1,3}$/', $type) !== 1
            || ! is_array($data) || array_is_list($data) || GatewayRecords::text($data, 'id') === null) {
            return null;
        }

        /** @var array<string, mixed> $data A JSON object's keys are text. */
        return new self($id, $type, GatewayRecords::moment(is_string($event['created'] ?? null) ? $event['created'] : null), $data);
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
     * What it tells the core, or null for an event that tells it nothing.
     *
     * @param  \DateTimeImmutable  $now  The time now, for an event that says no time.
     *
     * @throws PluginNonsense When the record it carries is not one its reference describes.
     */
    public function report(\DateTimeImmutable $now): ?PaymentReport
    {
        $at = $this->created ?? $now;
        if (str_starts_with($this->type, 'transaction.')) {
            $kind = $this->data['type'] ?? null;
            $reference = $this->systemReference();
            if ($kind === 'CHARGE') {
                $voided = GatewayRecords::voidedRefund($this->data, $now);
                if ($voided !== null) {
                    return new PaymentReport(PaymentReportKind::Refund, $voided['id'], $voided['at'], null, $voided['chargeId'], PaymentOutcome::Succeeded, null, $voided['amount']);
                }
                $charge = GatewayRecords::standing($this->data, 'CHARGE', $now);

                return new PaymentReport(PaymentReportKind::Charge, $charge['id'], $charge['at'], $reference, null, $charge['outcome'], $charge['reason'], $charge['amount']);
            }
            if ($kind === 'REFUND') {
                $refund = GatewayRecords::standing($this->data, 'REFUND', $now);
                $chargeId = GatewayRecords::text($this->data, 'charge_id');
                if ($chargeId === null) {
                    throw new PluginNonsense('A refund the gateway reported names no charge.');
                }

                return new PaymentReport(PaymentReportKind::Refund, $refund['id'], $refund['at'], $reference, $chargeId, $refund['outcome'], $refund['reason'], $refund['amount']);
            }

            return null;
        }
        if ($this->type === 'payment_method.updated' && ($this->data['type'] ?? 'card') === 'card') {
            $method = GatewayRecords::savedMethod($this->data);

            return new PaymentReport(PaymentReportKind::MethodUpdated, $method->token, $at, method: $method);
        }

        return null;
    }

    /**
     * Whether another copy of the event says what this one does, field for field and in the same words:
     * its id, its type and its record, whatever order the fields come in, and never a value read as the
     * same number written another way.
     *
     * @param  self  $other  The other copy.
     */
    public function sameAs(self $other): bool
    {
        return $this->id === $other->id && $this->type === $other->type
            && self::canonical($this->data) === self::canonical($other->data);
    }

    /**
     * A record as text, its fields in order of their names at every depth, for comparing two copies.
     *
     * @param  array<array-key, mixed>  $record  The record.
     */
    private static function canonical(array $record): string
    {
        $sorted = static function (mixed $value) use (&$sorted): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }

            return array_map($sorted, $value);
        };

        return (string) json_encode($sorted($record), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * The system's reference the plugin put in a transaction's `data`, when it is one.
     */
    private function systemReference(): ?string
    {
        $kept = $this->data['data'] ?? null;
        $reference = is_array($kept) ? ($kept[self::REFERENCE_KEY] ?? null) : null;

        return is_string($reference) && PaymentFields::isReference($reference) ? $reference : null;
    }
}
