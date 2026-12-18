<?php

declare(strict_types=1);

namespace App\Models\Joining;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Memberships\Plan;
use App\Models\People\WritesMoments;
use App\Models\Purchases\Purchase;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A purchase of a membership (docs/design.md MEM-4): the purchase and the plan it joins, written once when
 * the purchase is opened. What the person typed is the purchase's own working state, never here.
 *
 * @property int $id
 * @property string $public_id
 * @property int $purchase_id
 * @property int $plan_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('membership_purchases')]
#[Fillable(['purchase_id', 'plan_id'])]
final class MembershipPurchase extends Model implements AuditedRecord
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
            'purchase_id' => AuditClass::Ordinary,
            'plan_id' => AuditClass::Ordinary,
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
            'purchase_id' => AuditReference::toRecord(Purchase::class),
            'plan_id' => AuditReference::toRecord(Plan::class),
        ];
    }

    /**
     * The trail names a membership bought through its purchase (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'purchase_id';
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
            'purchase_id' => 'integer',
            'plan_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
