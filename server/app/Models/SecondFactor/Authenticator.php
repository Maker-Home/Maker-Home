<?php

declare(strict_types=1);

namespace App\Models\SecondFactor;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Http\Resources\FrontendAuthenticators\AuthenticatorApp;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\Audit\AuditReference;
use App\Support\Audit\PersonField;
use App\Support\Audit\PersonFields;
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
 * read back only to check a code. When a code of it was last accepted at a check is kept beside it; a
 * new app has none until then.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id
 * @property string $name What the person calls it, such as the phone it is on.
 * @property string $encrypted_secret The shared secret, encrypted for the purpose `authenticatorSecrets`.
 * @property ?CarbonImmutable $last_used_at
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
     * Each column's audit class: the secret is never in an entry, and what the person calls it is
     * sensitive (AUD-9).
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'name' => AuditClass::Sensitive,
            'encrypted_secret' => AuditClass::Secret,
            'last_used_at' => AuditClass::Ordinary,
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
     * The trail names an authenticator app through its person (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
    }

    /**
     * What a person calls an authenticator app is a field of that person, read in the trail by whoever
     * may see how they sign in today (AUD-7, AUD-9).
     */
    #[\Override]
    public static function auditPersonFields(): PersonFields
    {
        return new PersonFields(
            [
                'name' => [new PersonField(AuthenticatorApp::class, 'name')],
            ],
            'person_id',
        );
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
            'last_used_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
