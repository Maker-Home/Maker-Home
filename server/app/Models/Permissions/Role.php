<?php

declare(strict_types=1);

namespace App\Models\Permissions;

use App\Contracts\AuditedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Services\Permissions\RoleService;
use App\Support\Permissions\StartingRoles;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A role (PRM-1, PRM-3): a name, and the permissions it holds one by one, each a
 * {@see RolePermission} row. Roles are data: made, changed and
 * retired only through {@see RoleService}. A retired role keeps its row and gives nothing, and is found
 * by no lookup again. What a role gives is worked out from these facts when asked, never stored.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name What people call it.
 * @property ?CarbonImmutable $retired_at When it was retired; null while it is in use.
 * @property ?string $starting_key The key of the starting role it was made as ({@see StartingRoles}); null
 *                                 for a role an admin made.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('roles')]
#[Fillable(['name', 'retired_at'])]
final class Role extends Model implements AuditedRecord, Referable
{
    use Audited;
    use HasPublicId;

    /** How a moment is given to the database, with microseconds and offset. */
    public const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** The most certifications a role needs of the people who hold it, which the rules of changeRole, createRole and previewRoleNeeds refuse past. */
    public const int MOST_NEEDED_CERTIFICATIONS = 50;

    /**
     * The format the model writes its moments in.
     */
    #[\Override]
    public function getDateFormat(): string
    {
        return self::MOMENT_FORMAT;
    }

    /**
     * Each column's audit class.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return ['public_id' => AuditClass::Ordinary, 'name' => AuditClass::Ordinary, 'starting_key' => AuditClass::Ordinary, 'retired_at' => AuditClass::Ordinary];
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
            'retired_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The record's public id, as a reference names it.
     */
    #[\Override]
    public function referenceId(): PublicId
    {
        return $this->publicId();
    }

    /**
     * The name a reference gives it.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->name;
    }
}
