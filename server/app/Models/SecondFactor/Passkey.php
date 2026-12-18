<?php

declare(strict_types=1);

namespace App\Models\SecondFactor;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Http\Resources\FrontendAuthenticators\ListedPasskey;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\Audit\AuditReference;
use App\Support\Audit\PersonField;
use App\Support\Audit\PersonFields;
use App\Support\FirstParty\FrontendOrigin;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Laravel\Passkeys\Passkey as LibraryPasskey;

/**
 * One passkey or security key a person registered as a second factor (docs/design.md SEC-2, D117, D170):
 * the public-key credential the passkeys library verified and keeps, named by the credential's id, with
 * what the person calls it and when it was last used. Registered and removed only through
 * {@see SecondFactorService}; the library's actions write it when it verifies an assertion, which keeps
 * the authenticator's signature counter, inside the transaction of the check.
 *
 * It is the library's model made a record: the library reads and writes it through this class (the
 * second factor part's service provider names it), so every write goes through the audit path. The
 * library's owner column is `user_id`; here the owner is the person, in `person_id`, and the library's
 * name for it reads that column, so the library's own relation to the owner finds the person. Nothing in the credential is secret: it holds the public key.
 *
 * A passkey belongs to the address it was made at (R274), kept in `origin` as an origin in canonical
 * form ({@see FrontendOrigin}): a first-party frontend's, or the server's own. It is set
 * when the passkey is stored and never changed. A check offers and accepts only the passkeys of the
 * address it is made at; whether a person has a second factor counts every passkey, wherever it belongs.
 *
 * How it was registered is kept beside it (SEC-70): whether the authenticator verified the person when it
 * made the credential, and whether the credential is discoverable as far as the browser said. A passkey
 * signs a person in by itself only where the first is true and the second is not false
 * ({@see signsIn()}); one registered before these were recorded holds null in both, and stays a second
 * factor alone.
 *
 * It belongs to one person, so the permission function reaches it through that person (PRM-15).
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id
 * @property string $name What the person calls it.
 * @property string $credential_id The credential's id, base64url without padding.
 * @property array<string, mixed> $credential The credential record as the library writes it.
 * @property string $origin The address it was made at and is checked for, as an origin.
 * @property ?bool $registered_with_user_verification Whether the authenticator verified the person at registration; null for one registered before it was recorded.
 * @property ?bool $discoverable Whether the credential is discoverable, as the browser said at registration; null where it did not say.
 * @property ?CarbonImmutable $last_used_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('passkeys')]
#[Fillable(['person_id', 'name', 'credential_id', 'credential', 'origin', 'registered_with_user_verification', 'discoverable', 'last_used_at'])]
final class Passkey extends LibraryPasskey implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. What the person calls it is sensitive (AUD-9).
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
            'credential_id' => AuditClass::Ordinary,
            'credential' => AuditClass::Ordinary,
            'origin' => AuditClass::Ordinary,
            'registered_with_user_verification' => AuditClass::Ordinary,
            'discoverable' => AuditClass::Ordinary,
            'last_used_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to. The credential's id names no row: the trail records that it
     * changed, and the credential beside it, which is in the trail, carries it.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['person_id' => AuditReference::toRecord(Person::class), 'credential_id' => AuditReference::withheld()];
    }

    /**
     * The trail names a passkey through its person (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
    }

    /**
     * What a person calls a passkey is a field of that person, read in the trail by whoever may see how
     * they sign in today (AUD-7, AUD-9).
     */
    #[\Override]
    public static function auditPersonFields(): PersonFields
    {
        return new PersonFields(
            [
                'name' => [new PersonField(ListedPasskey::class, 'name')],
            ],
            'person_id',
        );
    }

    /**
     * The library's name for the owner column, read from `person_id`: the library's own relation to the
     * owner reads it, as a {@see PasskeyOwner}, the owner model the part names to the library.
     *
     * @return Attribute<int, never>
     */
    protected function userId(): Attribute
    {
        return Attribute::get(fn (): int => $this->person_id);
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
            'credential' => 'array',
            'registered_with_user_verification' => 'boolean',
            'discoverable' => 'boolean',
            'last_used_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Whether it signs a person in by itself (SEC-70): registered with user verification, and not said to
     * be other than discoverable.
     */
    public function signsIn(): bool
    {
        return $this->registered_with_user_verification === true && $this->discoverable !== false;
    }

    /**
     * The row key of the person whose passkey it is.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
    }
}
