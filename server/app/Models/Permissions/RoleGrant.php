<?php

declare(strict_types=1);

namespace App\Models\Permissions;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Services\Permissions\RoleGrantService;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One person's holding of one role, a given role (docs/design.md PRM-4, PRM-6, PRM-7): who holds it,
 * which role, who gave it, and when it ends by itself, if it does. It holds from when it is made until
 * its end; ending it sets the end to that moment, so the row stays beside its entries. Made, changed
 * and ended only through {@see RoleGrantService}. Who gave it is null where the command line gave it
 * (OPS-31).
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id The person who holds it.
 * @property int $role_id The role.
 * @property ?int $given_by_person_id The person who gave it; null for the command line or the system.
 * @property ?CarbonImmutable $ends_at When it ends; null while it holds until ended.
 * @property CarbonImmutable $created_at When it was given.
 * @property CarbonImmutable $updated_at
 */
#[Table('role_grants')]
#[Fillable(['person_id', 'role_id', 'given_by_person_id', 'ends_at'])]
final class RoleGrant extends Model implements AuditedRecord, RecordOfPerson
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
            'person_id' => AuditClass::Ordinary,
            'role_id' => AuditClass::Ordinary,
            'given_by_person_id' => AuditClass::Ordinary,
            'ends_at' => AuditClass::Ordinary,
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
            'person_id' => AuditReference::toRecord(Person::class),
            'role_id' => AuditReference::toRecord(Role::class),
            'given_by_person_id' => AuditReference::toRecord(Person::class),
        ];
    }

    /**
     * The person who holds it.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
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
            'person_id' => 'integer',
            'role_id' => 'integer',
            'given_by_person_id' => 'integer',
            'ends_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
