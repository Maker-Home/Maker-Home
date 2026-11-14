<?php

declare(strict_types=1);

namespace App\Models\Imports;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Integrations\PluginRecord;
use App\Models\People\WritesMoments;
use App\Services\Imports\ImportedMembershipRecords;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * What an import source says of one record of a membership it gives (docs/design.md MIG-2, MIG-23): the
 * source's ids of its person and its plan, its last paid day, whether it is in force, the first day the
 * person ever became a member and whether it renews automatically, each as the source gives it. One for
 * each record a source gives, placed here or not. It is the source's word and nothing more: nothing acts
 * on it, standing never reads it and no operation answers it yet. Written only through
 * {@see ImportedMembershipRecords}, which each run brings up to date.
 *
 * @property int $id
 * @property string $public_id
 * @property int $plugin_id The import source's plugin record.
 * @property string $source_reference The source's own id for the record.
 * @property string $person_reference The source's id for the person the record is of.
 * @property string $plan_reference The source's id for its plan.
 * @property ?string $paid_through Its last paid day, `Y-m-d`; null where the source gives none.
 * @property bool $in_force Whether the source counts it as held now.
 * @property ?string $member_since The first day the person ever became a member, `Y-m-d`; null where the source gives none.
 * @property ?bool $renews_automatically Whether the source says it renews automatically; null where it says nothing.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('imported_membership_records')]
#[Fillable(['plugin_id', 'source_reference', 'person_reference', 'plan_reference', 'paid_through', 'in_force', 'member_since', 'renews_automatically'])]
final class ImportedMembershipRecord extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. The source's ids name nobody by themselves, and the days and the yes or
     * no are what a membership's own row keeps as ordinary.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'plugin_id' => AuditClass::Ordinary,
            'source_reference' => AuditClass::Ordinary,
            'person_reference' => AuditClass::Ordinary,
            'plan_reference' => AuditClass::Ordinary,
            'paid_through' => AuditClass::Ordinary,
            'in_force' => AuditClass::Ordinary,
            'member_since' => AuditClass::Ordinary,
            'renews_automatically' => AuditClass::Ordinary,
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
            'plugin_id' => AuditReference::toRecord(PluginRecord::class),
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
            'plugin_id' => 'integer',
            'in_force' => 'boolean',
            'renews_automatically' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
