<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Support\Audit\AuditReference;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * A record that refers to others, for the audit path's tests: to an audited thing, kept as its public
 * id, and to a queued job, a working table's row, withheld.
 *
 * @property int $id
 * @property string $public_id
 * @property ?int $audited_thing_id
 * @property ?int $job_id
 */
#[Unguarded]
#[Table('audit_test_links')]
class AuditedLink extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;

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
            'label' => AuditClass::Ordinary,
            'audited_thing_id' => AuditClass::Ordinary,
            'job_id' => AuditClass::Ordinary,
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
            'audited_thing_id' => AuditReference::toRecord(AuditedThing::class),
            'job_id' => AuditReference::withheld(),
        ];
    }
}
