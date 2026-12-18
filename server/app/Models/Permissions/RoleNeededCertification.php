<?php

declare(strict_types=1);

namespace App\Models\Permissions;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Certifications\Certification;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Services\Permissions\RoleService;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One certification a role needs (docs/design.md PRM-7): a holding of the role counts for its holder only
 * while the holder's holding of each certification it needs counts, worked out at each call and never
 * stored. Made and removed only through {@see RoleService}, as the role is made or changed; a role needs
 * each at most once. Its audit entry names the role, so the change is in the role's trail.
 *
 * @property int $id
 * @property string $public_id
 * @property int $role_id The role.
 * @property int $certification_id The certification it needs.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('role_needed_certifications')]
#[Fillable(['role_id', 'certification_id'])]
final class RoleNeededCertification extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;

    /**
     * The format the model writes its moments in.
     */
    #[\Override]
    public function getDateFormat(): string
    {
        return Role::MOMENT_FORMAT;
    }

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
            'role_id' => AuditClass::Ordinary,
            'certification_id' => AuditClass::Ordinary,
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
            'role_id' => AuditReference::toRecord(Role::class),
            'certification_id' => AuditReference::toRecord(Certification::class),
        ];
    }

    /**
     * The trail names a certification a role needs through its role (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'role_id';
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
            'role_id' => 'integer',
            'certification_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
