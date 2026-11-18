<?php

declare(strict_types=1);

namespace App\Models\InstructorPay;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Events\Event;
use App\Services\InstructorPay\PayArrangements;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * How the instructors of one class are paid, in place of what its course says (docs/design.md INS-3). One
 * for a class at most; written through {@see PayArrangements}.
 *
 * Its public id is for the audit trail alone: the API names it by its class.
 *
 * @property int $id
 * @property string $public_id
 * @property int $event_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('event_pay_arrangements')]
#[Fillable(['event_id', 'type', 'amount', 'currency', 'per', 'hours', 'percent', 'materials_fee_counts'])]
final class EventPayArrangement extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use KeepsPayTerms;

    /**
     * Each column's audit class: nothing here is a secret or a contact detail.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return self::ordinary(['event_id']);
    }

    /**
     * What each reference column refers to.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['event_id' => AuditReference::toRecord(Event::class)];
    }

    /**
     * The columns' PHP types.
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return ['event_id' => 'integer', ...self::termCasts()];
    }
}
