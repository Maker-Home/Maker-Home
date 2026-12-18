<?php

declare(strict_types=1);

namespace App\Models\PaymentReports;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Integrations\PaymentDisputeState;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\People\WritesMoments;
use App\Services\PaymentReports\Disputes;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One report of where a dispute stands (docs/design.md PAY-11, INT-16): opened, won or lost, at the payment
 * company's own time, with the amount the report names. The newest by that time is where the dispute
 * stands, so a report that arrives late never undoes a newer one; the same report twice is one row. Kept as
 * written; written only through {@see Disputes}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $dispute_id
 * @property PaymentDisputeState $state
 * @property CarbonImmutable $happened_at When it came to stand so, by the payment company.
 * @property ?int $amount The amount the report names, in minor units; null where it names none.
 * @property ?string $currency
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('dispute_events')]
#[Fillable(['dispute_id', 'state', 'happened_at', 'amount', 'currency'])]
final class DisputeEvent extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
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
            'dispute_id' => AuditClass::Ordinary,
            'state' => AuditClass::Ordinary,
            'happened_at' => AuditClass::Ordinary,
            'amount' => AuditClass::Ordinary,
            'currency' => AuditClass::Ordinary,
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
            'dispute_id' => AuditReference::toRecord(Dispute::class),
        ];
    }

    /**
     * The trail names an event of a dispute through its dispute (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'dispute_id';
    }

    /**
     * It names no person.
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return [];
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
            'dispute_id' => 'integer',
            'state' => PaymentDisputeState::class,
            'happened_at' => 'immutable_datetime',
            'amount' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
