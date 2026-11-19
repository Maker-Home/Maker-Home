<?php

declare(strict_types=1);

namespace App\Models\Payments;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Payments\PaymentsDropReason;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Payments\Charger;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A charge of a person's money through a payment plugin (docs/design.md PAY-16, section 8.2): ordered in
 * the transaction of whatever wanted the money, with what ordered it, the method it is charged to, the
 * amount, and whether the payer was there, and then carried out by a worker. Its public id is the
 * reference the payment company keeps for it, and the idempotency key of every call about it is made from that
 * id, so a repeat charges once and a lost answer is found by reading it. What it pays is its
 * {@see ChargeLine} rows. Written only through {@see Charger} and its worker; the admin who ordered it
 * for a payer is named on it (D197).
 *
 * @property int $id
 * @property string $public_id
 * @property ?int $person_id Whose money: the payer; null for a purchase's charge until it succeeds and its buyer is on record.
 * @property int $plugin_id The plugin it goes through.
 * @property ?int $payment_method_id The saved method it is charged to; null for one a payer's entry gives.
 * @property PaymentsChargeOrigin $origin
 * @property ?string $origin_key What made it, unique, so the same order made twice is one charge.
 * @property PaymentsChargeState $state
 * @property int $amount In minor units, above nothing.
 * @property string $currency
 * @property string $description What it is for, as the payer's statement may show it.
 * @property bool $payer_present Whether the payer was there when it was ordered, so it is dropped unsent past its life.
 * @property ?int $ordered_by_person_id The admin who ordered it for the payer; null where the payer or the system did.
 * @property ?int $ordered_by_integration_key_id The integration key that ordered it, where a key called alone; null otherwise.
 * @property CarbonImmutable $ordered_at
 * @property ?CarbonImmutable $sent_at When it was last sent to the plugin.
 * @property ?CarbonImmutable $first_sent_at When it was first sent to the plugin, never written again, which it is stuck counted from.
 * @property ?PaymentOutcome $reported_outcome What a later report of the payment company said that contradicts how it was settled here; null where none did.
 * @property ?CarbonImmutable $reported_at When that report came; null with it.
 * @property ?CarbonImmutable $settled_at When it came to stand where it does for good.
 * @property ?CarbonImmutable $follow_up_told_at When what follows its outcome was told, in the transaction that told it; null while it is not.
 * @property ?string $company_reference The payment company's own id for it.
 * @property ?PaymentFailureReason $failure_reason Why it failed; only of a failed charge.
 * @property ?string $detail The payment company's own code or words for its outcome, for an admin; of a charge dropped, why ({@see PaymentsDropReason}).
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('charges')]
#[Fillable(['person_id', 'plugin_id', 'payment_method_id', 'origin', 'origin_key', 'state', 'amount', 'currency', 'description', 'payer_present', 'ordered_by_person_id', 'ordered_by_integration_key_id', 'ordered_at', 'sent_at', 'first_sent_at', 'settled_at', 'follow_up_told_at', 'company_reference', 'failure_reason', 'detail', 'reported_outcome', 'reported_at'])]
final class Charge extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: amounts, states and words are ordinary, and who it belongs to is a
     * reference.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'plugin_id' => AuditClass::Ordinary,
            'payment_method_id' => AuditClass::Ordinary,
            'origin' => AuditClass::Ordinary,
            'origin_key' => AuditClass::Ordinary,
            'state' => AuditClass::Ordinary,
            'amount' => AuditClass::Ordinary,
            'currency' => AuditClass::Ordinary,
            'description' => AuditClass::Ordinary,
            'payer_present' => AuditClass::Ordinary,
            'ordered_by_person_id' => AuditClass::Ordinary,
            'ordered_by_integration_key_id' => AuditClass::Ordinary,
            'ordered_at' => AuditClass::Ordinary,
            'sent_at' => AuditClass::Ordinary,
            'first_sent_at' => AuditClass::Ordinary,
            'reported_outcome' => AuditClass::Ordinary,
            'reported_at' => AuditClass::Ordinary,
            'settled_at' => AuditClass::Ordinary,
            'follow_up_told_at' => AuditClass::Ordinary,
            'company_reference' => AuditClass::Ordinary,
            'failure_reason' => AuditClass::Ordinary,
            'detail' => AuditClass::Ordinary,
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
            'person_id' => AuditReference::toRecord(Person::class),
            'plugin_id' => AuditReference::toRecord(PluginRecord::class),
            'payment_method_id' => AuditReference::toRecord(PaymentMethod::class),
            'ordered_by_person_id' => AuditReference::toRecord(Person::class),
            'ordered_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The row key of the person it belongs to: its payer; 0, which names nobody, for a purchase's charge
     * whose buyer is not on record yet, so only a caller who may see any charge reaches it.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id ?? 0;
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
            'person_id' => 'integer',
            'plugin_id' => 'integer',
            'payment_method_id' => 'integer',
            'origin' => PaymentsChargeOrigin::class,
            'state' => PaymentsChargeState::class,
            'amount' => 'integer',
            'payer_present' => 'boolean',
            'ordered_by_person_id' => 'integer',
            'ordered_by_integration_key_id' => 'integer',
            'ordered_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'first_sent_at' => 'immutable_datetime',
            'reported_outcome' => PaymentOutcome::class,
            'reported_at' => 'immutable_datetime',
            'settled_at' => 'immutable_datetime',
            'follow_up_told_at' => 'immutable_datetime',
            'failure_reason' => PaymentFailureReason::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
