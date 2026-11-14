<?php

declare(strict_types=1);

namespace App\Models\Pricing;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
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
 * One use of a discount code, claimed by the order of a charge (docs/design.md PAY-17; the plan's decision
 * 11): the code, the person who pays, and the order's own reference, one claim an order and a code. A
 * claim not released is a use; one released, because its order was dropped or failed, is not. The one
 * change a row takes is its release, and a merge of two people moving its payer (MEM-14). Written only
 * through {@see DiscountRedemptions}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $discount_code_id
 * @property int $person_id The person who pays.
 * @property string $order_reference The reference of the order that claimed it.
 * @property ?CarbonImmutable $released_at When it was released; null while it is a use.
 * @property CarbonImmutable $created_at When it was claimed.
 * @property CarbonImmutable $updated_at
 */
#[Table('discount_redemptions')]
#[Fillable(['discount_code_id', 'person_id', 'order_reference', 'released_at'])]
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
            'order_reference' => AuditClass::Ordinary,
            'released_at' => AuditClass::Ordinary,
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
            'discount_code_id' => AuditReference::toRecord(DiscountCode::class),
            'person_id' => AuditReference::toRecord(Person::class),
        ];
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
            'released_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
