<?php

declare(strict_types=1);

namespace Providers\AffiniPay;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\ProviderNonsense;
use App\Enums\Integrations\PaymentReportKind;
use App\Support\Integrations\PaymentFields;

/**
 * One event of the gateway, as it posts one to the account's events address and as `/v1/events/{id}`
 * answers it (its API reference, "Event Handling"): an `id`, a `type`, when it was `created`, and its
 * `data`, the record it is about as it then stood.
 *
 * The gateway signs nothing it posts, and its reference says anyone can post to that address, so an
 * event that arrives proves nothing by itself: it names the event, and the gateway is asked for that
 * event by its id ({@see AffiniPayProvider::askBack()}). Its report is worked out from what it carries
 * ({@see report()}), the same way for the call and for the gateway's answer, so the two are compared by
 * what the core would be told.
 *
 * The events reported: `transaction.*` for a charge or a refund, by the transaction's own id and the
 * system's reference the provider put in its `data`, at the transaction's own time, so reports of one
 * charge are ordered as it changed and never as its events arrived; `payment_method.updated`, the
 * gateway's account updater having changed a saved card, at the event's time. Every other event is taken
 * and reports nothing.
 */
final readonly class GatewayEvent
{
    /** What an event's id looks like. */
    private const string ID = '/^[A-Za-z0-9_-]{1,100}$/';

    /** The key of a transaction's `data` under which the provider keeps the system's reference. */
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
     * @throws ProviderNonsense When the record it carries is not one its reference describes.
     */
    public function report(\DateTimeImmutable $now): ?PaymentReport
    {
        $at = $this->created ?? $now;
        if (str_starts_with($this->type, 'transaction.')) {
            $kind = $this->data['type'] ?? null;
            $reference = $this->systemReference();
            if ($kind === 'CHARGE') {
                $charge = GatewayRecords::charge($this->data, $reference ?? 'unknown', $now);

                return new PaymentReport(PaymentReportKind::Charge, GatewayRecords::id($this->data), $charge->at, $reference, null, $charge->outcome, $charge->failureReason, $charge->amount);
            }
            if ($kind === 'REFUND') {
                $refund = GatewayRecords::refund($this->data, $reference ?? 'unknown', $now);
                $chargeId = GatewayRecords::text($this->data, 'charge_id');
                if ($chargeId === null) {
                    throw new ProviderNonsense('A refund the gateway reported names no charge.');
                }

                return new PaymentReport(PaymentReportKind::Refund, GatewayRecords::id($this->data), $refund->at, $reference, $chargeId, $refund->outcome, $refund->failureReason, $refund->amount);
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
     * The system's reference the provider put in a transaction's `data`, when it is one.
     */
    private function systemReference(): ?string
    {
        $kept = $this->data['data'] ?? null;
        $reference = is_array($kept) ? ($kept[self::REFERENCE_KEY] ?? null) : null;

        return is_string($reference) && PaymentFields::isReference($reference) ? $reference : null;
    }
}
