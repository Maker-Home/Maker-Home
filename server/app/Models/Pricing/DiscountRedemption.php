<?php

declare(strict_types=1);

namespace App\Models\Pricing;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Pricing\ClaimingOrderType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Pricing\DiscountRedemptions;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One use of a discount code, claimed by an order (docs/design.md PAY-17; the plan's decision 11): the
 * code, the person who pays, and the order's type and own reference, one claim an order and a code. A
 * claim not released is a use while its order is live; one released, because its order was dropped or
 * failed or an admin freed it, is not. The changes a row takes are its release, its payer given when the
 * purchase that claimed it is completed, a merge of two people moving its payer (MEM-14), and, for an order
 * of a type that claims again, its claim made a use once more. Written only through {@see DiscountRedemptions}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $discount_code_id
 * @property ?int $person_id The person who pays; null for a purchase's buyer not yet on record, until the purchase
 *                           is completed.
 * @property ?ClaimingOrderType $order_type The type of the order that claimed it; null for a claim made
 *                                          before claims named their type, which always counts.
 * @property string $order_reference The reference of the order that claimed it, within its type.
 * @property ?CarbonImmutable $released_at When it was released; null while it is a use.
 * @property CarbonImmutable $created_at When it was claimed.
 * @property CarbonImmutable $updated_at
 */
#[Table('discount_redemptions')]
#[Fillable(['discount_code_id', 'person_id', 'order_type', 'order_reference', 'released_at'])]
final class DiscountRedemption extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'discount_code_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'order_type' => AuditClass::Ordinary,
            'order_reference' => AuditClass::Ordinary,
            'released_at' => AuditClass::Ordinary,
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
            'discount_code_id' => AuditReference::toRecord(DiscountCode::class),
            'person_id' => AuditReference::toRecord(Person::class),
        ];
    }

    /**
     * The trail names a use of a discount code through its code (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'discount_code_id';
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
            'discount_code_id' => 'integer',
            'person_id' => 'integer',
            'order_type' => ClaimingOrderType::class,
            'released_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
