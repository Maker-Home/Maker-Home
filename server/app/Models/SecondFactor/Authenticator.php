<?php

declare(strict_types=1);

namespace App\Models\SecondFactor;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One authenticator app a person set up as a second factor (docs/design.md SEC-2, D117): its name and
 * the secret the app and the server share, from which both work out each code. Made and removed only
 * through {@see SecondFactorService}.
 *
 * The secret is held only encrypted through the keyring, for its own purpose, never in Laravel's
 * encrypted cast (SEC-64), and is secret in the trail: an entry says it was set and never holds it. It is
 * read back only to check a code.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id
 * @property string $name What the person calls it, such as the phone it is on.
 * @property string $encrypted_secret The shared secret, encrypted for the purpose `authenticatorSecrets`.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('authenticators')]
#[Fillable(['person_id', 'name', 'encrypted_secret'])]
final class Authenticator extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the secret is never in an entry.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'encrypted_secret' => AuditClass::Secret,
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
        return ['person_id' => AuditReference::toRecord(Person::class)];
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
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
