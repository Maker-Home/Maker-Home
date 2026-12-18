<?php

declare(strict_types=1);

namespace App\Models\Memberships;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Memberships\PlanChangeState;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Ledger\Invoice;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\Memberships\MembershipPlans;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change of a membership's plan (docs/design.md MEM-7, PAY-38 to PAY-44): the plan it moves from and to,
 * where it stands, the day it takes effect, who asked for it, and for a change made at once the invoice of
 * its two lines and the charge ordered for it, and for a move down made now the refund it ordered. The plan of a membership on a day is worked out from the
 * changes in effect by that day ({@see MembershipPlans}), never stored twice (P6).
 * Written only through {@see MembershipPlanChanges}.
 *
 * It belongs to the person its membership belongs to now, whose relationship to a caller the permission
 * function reads (PRM-15).
 *
 * @property int $id
 * @property string $public_id
 * @property int $membership_id
 * @property int $from_plan_id
 * @property int $to_plan_id
 * @property PlanChangeState $state
 * @property string $effective_on The day it takes effect, or took effect, `Y-m-d`.
 * @property ?int $invoice_id The invoice of a change made at once; null for one on the next billing day.
 * @property ?int $charge_id The charge ordered for a change made at once; null where nothing was charged.
 * @property ?int $refund_order_id The refund of the difference a move down made now ordered to the payment that paid the present term; null where none was ordered.
 * @property ?int $requested_by_person_id Who asked for it: the payer, or an admin acting for them.
 * @property ?int $requested_by_integration_key_id The integration key that asked for it, where a key called alone; null otherwise.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('membership_plan_changes')]
#[Fillable(['membership_id', 'from_plan_id', 'to_plan_id', 'state', 'effective_on', 'invoice_id', 'charge_id', 'refund_order_id', 'requested_by_person_id', 'requested_by_integration_key_id'])]
final class MembershipPlanChange extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing in it is personal beyond whose it is.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'membership_id', 'from_plan_id', 'to_plan_id', 'state', 'effective_on', 'invoice_id', 'charge_id', 'refund_order_id', 'requested_by_person_id', 'requested_by_integration_key_id'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }

        return $classes;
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
            'membership_id' => AuditReference::toOwner(Membership::class),
            'from_plan_id' => AuditReference::toRecord(Plan::class),
            'to_plan_id' => AuditReference::toRecord(Plan::class),
            'invoice_id' => AuditReference::toRecord(Invoice::class),
            'charge_id' => AuditReference::toRecord(Charge::class),
            'refund_order_id' => AuditReference::toRecord(RefundOrder::class),
            'requested_by_person_id' => AuditReference::toRecord(Person::class),
            'requested_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names a change of plan through its membership (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'membership_id';
    }

    /**
     * The person its membership belongs to now: its holder, or for a membership that covers a household
     * the household's payer now (R207); 0, which names nobody, for a membership no longer on file.
     */
    #[\Override]
    public function personKey(): int
    {
        $membership = $this->membership;

        return $membership instanceof Membership ? $membership->personKey() : 0;
    }

    /**
     * The membership whose plan it changes.
     *
     * @return BelongsTo<Membership, $this>
     */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    /**
     * The refund of the difference a move down made now ordered.
     *
     * @return BelongsTo<RefundOrder, $this>
     */
    public function refundOrder(): BelongsTo
    {
        return $this->belongsTo(RefundOrder::class);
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
            'membership_id' => 'integer',
            'from_plan_id' => 'integer',
            'to_plan_id' => 'integer',
            'state' => PlanChangeState::class,
            'invoice_id' => 'integer',
            'charge_id' => 'integer',
            'refund_order_id' => 'integer',
            'requested_by_person_id' => 'integer',
            'requested_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
