<?php

declare(strict_types=1);

namespace App\Models\Permissions;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Catalogue\HoldingLimitType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Services\Permissions\RoleGrantReader;
use App\Services\Permissions\RoleGrantService;
use App\Support\Audit\AuditReference;
use App\Support\Permissions\GrantLimit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One person's holding of one role, a given role (docs/design.md PRM-4, PRM-6, PRM-7): who holds it,
 * which role, who gave it, and when it ends by itself, if it does. It holds from when it is made until
 * its end; ending it sets the end to that moment, so the row stays beside its entries. Made, changed
 * and ended only through {@see RoleGrantService}. Who gave it is a person or an integration key, at most
 * one, and neither where the command line gave it (OPS-31). It may carry a limit, one record of one type (PRM-5), kept as the type and that record's
 * public id, both or neither.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id The person who holds it.
 * @property int $role_id The role.
 * @property ?int $granted_by_person_id The person who gave it; null for a key, the command line or the system.
 * @property ?int $granted_by_integration_key_id The integration key that gave it, where a key called alone; null otherwise.
 * @property ?CarbonImmutable $ends_at When it ends; null while it holds until ended.
 * @property ?string $limit_type The type of record it is limited to, a {@see HoldingLimitType} value; null for no limit.
 * @property ?string $limit_record The public id of the record it is limited to; null for no limit.
 * @property CarbonImmutable $created_at When it was given.
 * @property CarbonImmutable $updated_at
 */
#[Table('role_grants')]
#[Fillable(['person_id', 'role_id', 'granted_by_person_id', 'granted_by_integration_key_id', 'ends_at', 'limit_type', 'limit_record'])]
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
            'granted_by_person_id' => AuditClass::Ordinary,
            'granted_by_integration_key_id' => AuditClass::Ordinary,
            'ends_at' => AuditClass::Ordinary,
            'limit_type' => AuditClass::Ordinary,
            'limit_record' => AuditClass::Ordinary,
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
            'granted_by_person_id' => AuditReference::toRecord(Person::class),
            'granted_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names the row through its role (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'role_id';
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
     * The limit it carries; null for none. A type the catalogue no longer holds is answered false, which
     * {@see RoleGrantReader} reads as a holding that gives nothing, so a holding is never widened by a rename.
     *
     * @return GrantLimit|false|null The limit; null for none; false for a type the catalogue no longer holds.
     */
    public function limit(): GrantLimit|false|null
    {
        if ($this->limit_type === null || $this->limit_record === null) {
            return null;
        }
        $type = HoldingLimitType::tryFrom($this->limit_type);

        return $type === null ? false : new GrantLimit($type, $this->limit_record);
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
            'granted_by_person_id' => 'integer',
            'granted_by_integration_key_id' => 'integer',
            'ends_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
