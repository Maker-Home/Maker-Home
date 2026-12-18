<?php

declare(strict_types=1);

namespace App\Models\SignInPages;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\SignInPages\Passwords;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A person's password, as Laravel's hasher keeps it (docs/design.md SEC-20): one a person, set and
 * checked only through {@see Passwords}. The hash is of the secret class, so an audit entry says only
 * that it changed; when it was last set is `updated_at`. A temporary password an admin set keeps the moment
 * it ends (SEC-69).
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id
 * @property string $hash The hasher's own text: the method, its parameters, the salt and the hash.
 * @property ?CarbonImmutable $temporary_until When a temporary password an admin set ends; null for one the person chose.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('passwords')]
#[Fillable(['person_id', 'hash', 'temporary_until'])]
final class Password extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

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
            'hash' => AuditClass::Secret,
            'temporary_until' => AuditClass::Ordinary,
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
        return ['person_id' => AuditReference::toRecord(Person::class)];
    }

    /**
     * The trail names a password through its person (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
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
            'temporary_until' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
