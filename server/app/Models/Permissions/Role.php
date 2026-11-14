<?php

declare(strict_types=1);

namespace App\Models\Permissions;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Services\Permissions\RoleService;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\StartingRoles;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A role (docs/design.md PRM-2, PRM-3, D58): a name, a level in each area, and the permissions that
 * stand apart which it carries, each a {@see RolePermissionApart} row. Roles are data: made, changed and
 * retired only through {@see RoleService}. A retired role keeps its row and gives nothing, and is found
 * by no lookup again. What a role gives is worked out from these facts when asked, never stored.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name What people call it.
 * @property string $members_level
 * @property string $money_level
 * @property string $events_level
 * @property string $certifications_level
 * @property string $access_level
 * @property string $messages_level
 * @property string $reports_level
 * @property string $system_level
 * @property ?CarbonImmutable $retired_at When it was retired; null while it is in use.
 * @property ?string $starting_key The key of the starting role it was made as ({@see StartingRoles}); null
 *                                 for a role an admin made.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('roles')]
#[Fillable([
    'name', 'members_level', 'money_level', 'events_level', 'certifications_level', 'access_level',
    'messages_level', 'reports_level', 'system_level', 'retired_at',
])]
final class Role extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;

    /** How a moment is given to the database, with microseconds and offset. */
    public const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * The column that holds an area's level.
     *
     * @param  Area  $area  The area.
     */
    public static function levelColumn(Area $area): string
    {
        return $area->value.'_level';
    }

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
        $classes = ['public_id' => AuditClass::Ordinary, 'name' => AuditClass::Ordinary];
        foreach (Area::cases() as $area) {
            $classes[self::levelColumn($area)] = AuditClass::Ordinary;
        }

        return [...$classes, 'starting_key' => AuditClass::Ordinary, 'retired_at' => AuditClass::Ordinary, 'created_at' => AuditClass::Ordinary, 'updated_at' => AuditClass::Ordinary];
    }

    /**
     * The role's level in each area.
     */
    public function levels(): AreaLevels
    {
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = Level::from((string) $this->getAttribute(self::levelColumn($area)));
        }

        return new AreaLevels($levels);
    }

    /**
     * Set the role's level in each area.
     *
     * @param  AreaLevels  $levels  The levels.
     */
    public function setLevels(AreaLevels $levels): void
    {
        foreach (Area::cases() as $area) {
            $this->setAttribute(self::levelColumn($area), $levels->of($area)->value);
        }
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
}
