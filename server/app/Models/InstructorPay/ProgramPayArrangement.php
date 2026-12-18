<?php

declare(strict_types=1);

namespace App\Models\InstructorPay;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Programs\Program;
use App\Services\InstructorPay\PayArrangements;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * How the instructors of every session of a program are paid, where the class states none of its own
 * (docs/design.md INS-3). One for a program at most; written through {@see PayArrangements}.
 *
 * Its public id is for the audit trail alone: the API names it by its program.
 *
 * @property int $id
 * @property string $public_id
 * @property int $program_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('program_pay_arrangements')]
#[Fillable(['program_id', 'type', 'amount', 'currency', 'hours', 'percent', 'materials_fee_counts'])]
final class ProgramPayArrangement extends Model implements AuditedRecord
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
        return self::ordinary(['program_id']);
    }

    /**
     * What each reference column refers to.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['program_id' => AuditReference::toRecord(Program::class)];
    }

    /**
     * The trail names a program's pay arrangement through its program (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'program_id';
    }

    /**
     * The columns' PHP types.
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return ['program_id' => 'integer', ...self::termCasts()];
    }
}
