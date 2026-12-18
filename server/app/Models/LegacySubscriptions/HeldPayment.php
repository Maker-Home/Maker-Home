<?php

declare(strict_types=1);

namespace App\Models\LegacySubscriptions;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\LegacySubscriptions\HeldPaymentReason;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Integrations\PluginRecord;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\People\WritesMoments;
use App\Services\LegacySubscriptions\HeldPayments;
use App\Services\LegacySubscriptions\LegacySubscriptionPayments;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A payment a payment company took for a subscription it runs itself that matches no member here, held
 * whole for the treasurer to assign (docs/design.md PAY-55, QUE-3): its plugin, the subscription's and the
 * payment's ids at the company, the amount, when it was taken, the payer's email address there, why it is
 * held, and, once it is assigned, the membership it was given to and the ledger's payment it became, or
 * once it went back, when. It is an item of the list of unmatched payments while it is neither. One
 * payment is held once. Written only through {@see LegacySubscriptionPayments} and, when an admin assigns
 * it, {@see HeldPayments}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $plugin_id The plugin whose call reported it.
 * @property string $subscription_reference The payment company's own id for the subscription.
 * @property string $payment_reference The payment company's own id for the payment.
 * @property int $amount In minor units, above nothing, as taken.
 * @property string $currency
 * @property CarbonImmutable $received_at When it was taken, by the payment company's own time.
 * @property ?string $payer_email The payer's email address at the payment company, where it gives one.
 * @property HeldPaymentReason $reason
 * @property ?int $assigned_membership_id The membership an admin gave it to; null while it is held.
 * @property ?int $assigned_payment_id The ledger's payment it became; null while it is held.
 * @property ?CarbonImmutable $given_back_at When it went back to the payer; null while it is held.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('held_payments')]
#[Fillable(['plugin_id', 'subscription_reference', 'payment_reference', 'amount', 'currency', 'received_at', 'payer_email', 'reason', 'assigned_membership_id', 'assigned_payment_id', 'given_back_at'])]
final class HeldPayment extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the payer's address is a contact detail, so sensitive (AUD-9).
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'plugin_id' => AuditClass::Ordinary,
            'subscription_reference' => AuditClass::Ordinary,
            'payment_reference' => AuditClass::Ordinary,
            'amount' => AuditClass::Ordinary,
            'currency' => AuditClass::Ordinary,
            'received_at' => AuditClass::Ordinary,
            'payer_email' => AuditClass::Sensitive,
            'reason' => AuditClass::Ordinary,
            'assigned_membership_id' => AuditClass::Ordinary,
            'assigned_payment_id' => AuditClass::Ordinary,
            'given_back_at' => AuditClass::Ordinary,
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
            'plugin_id' => AuditReference::toRecord(PluginRecord::class),
            'assigned_membership_id' => AuditReference::toRecord(Membership::class),
            'assigned_payment_id' => AuditReference::toRecord(Payment::class),
        ];
    }

    /**
     * The payment company's reference names the held payment in every entry, where its public id does not.
     *
     * @return list<string>
     */
    #[\Override]
    public static function auditNamingFields(): array
    {
        return ['payment_reference'];
    }

    /**
     * Whether it is still held: neither assigned nor given back.
     */
    public function isHeld(): bool
    {
        return $this->assigned_payment_id === null && $this->given_back_at === null;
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
            'plugin_id' => 'integer',
            'amount' => 'integer',
            'received_at' => 'immutable_datetime',
            'reason' => HeldPaymentReason::class,
            'assigned_membership_id' => 'integer',
            'assigned_payment_id' => 'integer',
            'given_back_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
