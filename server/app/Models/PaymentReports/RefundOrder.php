<?php

declare(strict_types=1);

namespace App\Models\PaymentReports;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentStatus;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Integrations\PluginRecord;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\PaymentReports\RefundOrders;
use App\Services\PaymentReports\RefundWorker;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An order to give money of a payment back to its payer through the payment company that took it
 * (docs/design.md PAY-10, PAY-50, SEC-59): the payment, its charge and its plugin, the amount, why, and the
 * admin who ordered it. Nothing moves until it is confirmed, by a second call that a reauthentication is given
 * for; it is then carried out by a worker as a charge is, under its own public id as the reference the
 * payment company keeps and the key every call about it is made under, so a repeat gives money back once
 * and a lost answer is found by sending it again. A payment that the import brought has no charge here: its
 * order keeps instead the payment company's own id for the charge, as it was ordered. Whether the member's
 * paid-through day moves back is the admin's answer at the order (D223), which counts only once the money
 * went back. What it gives back of each line is its
 * {@see RefundOrderLine} rows, and once the money went back the ledger's refund under the same reference.
 * Its payer is its payment's. Written only through {@see RefundOrders} and {@see RefundWorker}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $payment_id The payment it gives back of.
 * @property ?int $charge_id The charge that took that payment; null for a payment that the import brought.
 * @property ?string $charge_provider_reference The payment company's own id for the charge of a payment that the import brought; null for one with a charge here.
 * @property int $plugin_id The plugin that took it, which gives it back.
 * @property int $person_id The payer it goes back to: its payment's, moved with it by a merge.
 * @property int $amount In minor units, above nothing.
 * @property int $credit_amount What of the amount it takes of credit, in minor units: the whole of an order of a payment that paid no line, or of one that names a credit; of an order that names no lines, what the payment's credit awaiting a decision held of it, taken before its lines; nothing otherwise.
 * @property ?int $credit_id The credit it gives back the whole of, where it is not one its payment left: the credit a move down made now left (PAY-41); null for every other order.
 * @property string $currency
 * @property string $reason Why, as the admin wrote it.
 * @property ?int $ordered_by_person_id The admin who ordered it; null for a refund the system ordered itself.
 * @property ?int $ordered_by_integration_key_id The integration key that ordered it, where a key called alone; null otherwise.
 * @property CarbonImmutable $ordered_at
 * @property PaymentReportsRefundState $state Never `lapsed`, which is worked out when it is read.
 * @property ?int $confirmed_by_person_id The admin who confirmed it; null while it waits, and for a refund the system confirmed itself.
 * @property ?int $confirmed_by_integration_key_id The integration key that confirmed it, where a key called alone; null otherwise.
 * @property ?CarbonImmutable $confirmed_at
 * @property ?CarbonImmutable $sent_at When it was last sent to the plugin.
 * @property ?CarbonImmutable $first_sent_at When it was first sent to the plugin, never written again, which it is stuck counted from.
 * @property ?PaymentStatus $reported_outcome What a later report of the payment company said that contradicts how it was settled here; null where none did.
 * @property ?CarbonImmutable $reported_at When that report came; null with it.
 * @property ?CarbonImmutable $settled_at When it came to stand where it does for good.
 * @property ?string $given_back_on The day the money went back, `Y-m-d` in the organization's time zone; only of one that succeeded.
 * @property ?string $provider_reference The payment company's own id for it.
 * @property ?PaymentFailureReason $failure_reason Why it failed; only of a failed one.
 * @property ?string $detail The payment company's own code or words for its outcome, for an admin.
 * @property bool $moves_paid_through_back Whether the term it gives back the whole of no longer counts toward the paid-through day once it succeeded.
 * @property ?bool $credit_on_failure Whether what it would give back becomes credit the payer can spend where it fails: true on an order a person's own cancel of a registration made (EVT-7); null while the column's migration is pending, read as false.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('refund_orders')]
#[Fillable(['payment_id', 'charge_id', 'plugin_id', 'person_id', 'amount', 'credit_amount', 'currency', 'reason', 'ordered_by_person_id', 'ordered_by_integration_key_id', 'ordered_at', 'state', 'confirmed_by_person_id', 'confirmed_by_integration_key_id', 'confirmed_at', 'sent_at', 'first_sent_at', 'settled_at', 'given_back_on', 'provider_reference', 'failure_reason', 'detail', 'charge_provider_reference', 'moves_paid_through_back', 'reported_outcome', 'reported_at', 'credit_id', 'credit_on_failure'])]
final class RefundOrder extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: amounts, days and words are ordinary, and who it names is a reference.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'payment_id' => AuditClass::Ordinary,
            'charge_id' => AuditClass::Ordinary,
            'plugin_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'amount' => AuditClass::Ordinary,
            'credit_amount' => AuditClass::Ordinary,
            'credit_id' => AuditClass::Ordinary,
            'currency' => AuditClass::Ordinary,
            'reason' => AuditClass::Ordinary,
            'ordered_by_person_id' => AuditClass::Ordinary,
            'ordered_by_integration_key_id' => AuditClass::Ordinary,
            'ordered_at' => AuditClass::Ordinary,
            'state' => AuditClass::Ordinary,
            'confirmed_by_person_id' => AuditClass::Ordinary,
            'confirmed_by_integration_key_id' => AuditClass::Ordinary,
            'confirmed_at' => AuditClass::Ordinary,
            'sent_at' => AuditClass::Ordinary,
            'first_sent_at' => AuditClass::Ordinary,
            'reported_outcome' => AuditClass::Ordinary,
            'reported_at' => AuditClass::Ordinary,
            'settled_at' => AuditClass::Ordinary,
            'given_back_on' => AuditClass::Ordinary,
            'provider_reference' => AuditClass::Ordinary,
            'failure_reason' => AuditClass::Ordinary,
            'detail' => AuditClass::Ordinary,
            'charge_provider_reference' => AuditClass::Ordinary,
            'moves_paid_through_back' => AuditClass::Ordinary,
            'credit_on_failure' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'payment_id' => AuditReference::toRecord(Payment::class),
            'charge_id' => AuditReference::toRecord(Charge::class),
            'credit_id' => AuditReference::toRecord(Credit::class),
            'plugin_id' => AuditReference::toRecord(PluginRecord::class),
            'person_id' => AuditReference::toRecord(Person::class),
            'ordered_by_person_id' => AuditReference::toRecord(Person::class),
            'ordered_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'confirmed_by_person_id' => AuditReference::toRecord(Person::class),
            'confirmed_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The row key of the person it belongs to: its payer.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
    }

    /**
     * The columns' PHP types.
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'payment_id' => 'integer',
            'charge_id' => 'integer',
            'plugin_id' => 'integer',
            'person_id' => 'integer',
            'amount' => 'integer',
            'credit_amount' => 'integer',
            'credit_id' => 'integer',
            'ordered_by_person_id' => 'integer',
            'ordered_by_integration_key_id' => 'integer',
            'ordered_at' => 'immutable_datetime',
            'state' => PaymentReportsRefundState::class,
            'confirmed_by_person_id' => 'integer',
            'confirmed_by_integration_key_id' => 'integer',
            'confirmed_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'first_sent_at' => 'immutable_datetime',
            'reported_outcome' => PaymentStatus::class,
            'reported_at' => 'immutable_datetime',
            'settled_at' => 'immutable_datetime',
            'failure_reason' => PaymentFailureReason::class,
            'moves_paid_through_back' => 'boolean',
            'credit_on_failure' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
