<?php

declare(strict_types=1);

namespace App\Models\Permissions;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Catalogue\Permission;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Services\Permissions\RoleService;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One permission that stands apart from the levels, carried by one role (docs/design.md PRM-2, PRM-3).
 * Made and removed only through {@see RoleService}, as the role is changed; a role carries each at most
 * once.
 *
 * The key is read as the text it was stored as and mapped to the catalogue when asked
 * ({@see catalogued()}), so a key the code has since renamed or removed is answered as none and never
 * stops a row from being read. A migration that removes a key from the catalogue removes its rows
 * through this model, so the trail records it.
 *
 * @property int $id
 * @property string $public_id
 * @property int $role_id The role.
 * @property string $permission The permission's key, one that stands apart when it was stored.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('role_permissions_apart')]
#[Fillable(['role_id', 'permission'])]
final class RolePermissionApart extends Model implements AuditedRecord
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
            'permission' => AuditClass::Ordinary,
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
        return ['role_id' => AuditReference::toRecord(Role::class)];
    }

    /**
     * The permission, as the catalogue holds it now; null for a key it no longer holds.
     */
    public function catalogued(): ?Permission
    {
        return Permission::tryFrom($this->permission);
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
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
