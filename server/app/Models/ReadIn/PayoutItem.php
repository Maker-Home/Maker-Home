<?php

declare(strict_types=1);

namespace App\Models\ReadIn;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Payments\PaymentSettlementItemType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\ReadIn\Payouts;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One item of a payout (docs/design.md PAY-14, PAY-51, INT-18): a payment, refund or dispute it carried, or
 * a fee or other change, by the payment company's own id for it, with what it moved the payout by and the fee
 * the company kept of it; for a plugin that reads no items, a charge it carried, with neither. Which payment
 * here it was is worked out when asked, and never kept. Written once, with its payout, through {@see Payouts},
 * and never changed.
 *
 * @property int $id
 * @property string $public_id
 * @property int $payout_id The payout that carried it.
 * @property int $position Its place among the payout's items, from 0, in the plugin's order.
 * @property string $provider_reference The payment company's own id for the item.
 * @property PaymentSettlementItemType $type What it is.
 * @property ?int $amount What it moved the payout by, in minor units; null where the plugin reads no items.
 * @property ?int $fee What the company kept of it, in minor units; null where the plugin reads no items.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('payout_items')]
#[Fillable(['payout_id', 'position', 'provider_reference', 'type', 'amount', 'fee'])]
final class PayoutItem extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: all ordinary.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'payout_id' => AuditClass::Ordinary,
            'position' => AuditClass::Ordinary,
            'provider_reference' => AuditClass::Ordinary,
            'type' => AuditClass::Ordinary,
            'amount' => AuditClass::Ordinary,
            'fee' => AuditClass::Ordinary,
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
            'payout_id' => AuditReference::toRecord(Payout::class),
        ];
    }

    /**
     * The trail names an item of a payout through its payout (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'payout_id';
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
            'payout_id' => 'integer',
            'position' => 'integer',
            'type' => PaymentSettlementItemType::class,
            'amount' => 'integer',
            'fee' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
