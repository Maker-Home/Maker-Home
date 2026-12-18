<?php

declare(strict_types=1);

namespace App\Models\SignIn;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Catalogue\TokenScope;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignIn\SignInSessionEnd;
use App\Enums\SignIn\SignInSessionType;
use App\Http\Resources\SignIn\PersonalToken;
use App\Http\Resources\SignIn\SignInSession as SignInSessionResource;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\SignIn\SignInSessionService;
use App\Support\Audit\AuditReference;
use App\Support\Audit\PersonField;
use App\Support\Audit\PersonFields;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * One sign-in session (docs/design.md SEC-21, API-15, API-18, API-19, R54, R56): a browser signed in as
 * one person at the server's sign-in pages, or the record of a token that was issued and not signed in
 * for, where no factor is ever proven: a personal token, or a single-purpose link's token
 * ({@see SignInSessionType}). Made, proven and ended only through {@see SignInSessionService}, but a
 * link's, which its exchange makes. A link's session names the person the link was sent to or, where it
 * went to an address that belongs to no person on record, that address and no person; every other type
 * names its person.
 *
 * It is what Passport signs in, not the person: both guards' user provider finds it, a token's subject is its
 * public id, and the person is read through it. It holds when each factor was last proven, the address
 * and device it was made from, a personal token's name and end, and how it ended. When it was last used
 * is a working stamp of its own (`sign_in_session_uses`), so a call writes no audit entry. Whether it is
 * live (not ended, not idle past its limit, not past its greatest age or its end, its person neither
 * suspended nor merged away) is derived when asked, never stored. It has no password and no remember
 * token: the sign-in pages prove the person and then sign this record in.
 *
 * @property int $id
 * @property string $public_id
 * @property ?int $person_id Null only for a link's session that stands for an address.
 * @property ?string $address The address a link's session stands for, where it names no person (R56).
 * @property SignInSessionType $type
 * @property ?string $name A personal token's name; null for a browser.
 * @property string $device A few words naming the device and browser, or that it is a personal token.
 * @property string $made_from_address The caller's address when it was made.
 * @property ?CarbonImmutable $password_proven_at
 * @property ?CarbonImmutable $emailed_link_proven_at
 * @property ?CarbonImmutable $authenticator_code_proven_at
 * @property ?CarbonImmutable $passkey_proven_at
 * @property ?CarbonImmutable $development_sign_in_proven_at A sign-in by password on a development machine, which stands for the second factor there (OPS-37).
 * @property ?CarbonImmutable $expires_at A personal token's end; null for a browser.
 * @property ?list<string> $scopes What a personal token's person chose it may do, as it was made; null for
 *                                 every other type, and for a personal token made before the choice was kept.
 * @property ?CarbonImmutable $ended_at
 * @property ?SignInSessionEnd $end_reason
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read ?Person $person Null only for a link's session that stands for an address.
 */
#[Table('sign_in_sessions')]
#[Fillable([
    'person_id', 'type', 'name', 'device', 'made_from_address',
    'password_proven_at', 'emailed_link_proven_at', 'authenticator_code_proven_at', 'passkey_proven_at',
    'development_sign_in_proven_at', 'expires_at', 'ended_at', 'end_reason', 'address', 'scopes',
])]
final class SignInSession extends Model implements AuditedRecord, OAuthenticatable, RecordOfPerson
{
    use Audited;
    use HasApiTokens;
    use HasPublicId;
    use WritesMoments;

    /** The name of the user provider both guards read, in config/auth.php. */
    public const string PROVIDER = 'signInSessions';

    /**
     * Each column's audit class. A personal token's name, the device and the network address a session
     * was made from say something of the person, so they are sensitive (AUD-9). When a password sign-in on
     * a development machine was proven is excluded: it is the development stand-in for the second factor.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'type' => AuditClass::Ordinary,
            'name' => AuditClass::Sensitive,
            'device' => AuditClass::Sensitive,
            'made_from_address' => AuditClass::Sensitive,
            'password_proven_at' => AuditClass::Ordinary,
            'emailed_link_proven_at' => AuditClass::Ordinary,
            'authenticator_code_proven_at' => AuditClass::Ordinary,
            'passkey_proven_at' => AuditClass::Ordinary,
            'development_sign_in_proven_at' => AuditClass::Excluded,
            'expires_at' => AuditClass::Ordinary,
            'ended_at' => AuditClass::Ordinary,
            'end_reason' => AuditClass::Ordinary,
            'address' => AuditClass::Sensitive,
            'scopes' => AuditClass::Ordinary,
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
     * The trail names the row through its person (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
    }

    /**
     * A personal token's name and the device a session was made on are fields of the person signed in,
     * read in the trail by whoever may see how that person signs in today (AUD-7, AUD-9). The network
     * address it was made from is in no answer, so its values are shown to nobody (R159).
     */
    #[\Override]
    public static function auditPersonFields(): PersonFields
    {
        return new PersonFields(
            [
                'name' => [new PersonField(PersonalToken::class, 'name')],
                'device' => [new PersonField(SignInSessionResource::class, 'device')],
            ],
            'person_id',
        );
    }

    /**
     * The person signed in.
     *
     * @return BelongsTo<Person, $this>
     */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /**
     * When a factor was last proven in this session, or null when it never was.
     *
     * @param  SignInFactor  $factor  The factor.
     */
    public function provenAt(SignInFactor $factor): ?CarbonImmutable
    {
        $value = $this->getAttribute($factor->column());

        return $value instanceof CarbonImmutable ? $value : null;
    }

    /**
     * When a second factor was last proven in this session, or null when none ever was.
     */
    public function secondFactorProvenAt(): ?CarbonImmutable
    {
        $latest = null;
        foreach (SignInFactor::cases() as $factor) {
            $at = $factor->isSecondFactor() ? $this->provenAt($factor) : null;
            if ($at !== null && ($latest === null || $at->greaterThan($latest))) {
                $latest = $at;
            }
        }

        return $latest;
    }

    /**
     * Whether this is a personal token's session.
     */
    public function isPersonalToken(): bool
    {
        return $this->type === SignInSessionType::PersonalToken;
    }

    /**
     * What a personal token may do, as its person chose it when it was made (API-18): the scopes its record
     * keeps, in the catalogue's order, or everything for a token whose record keeps none, made before the
     * choice was kept. A value the catalogue no longer holds is left out, so a token whose record names none
     * the catalogue holds carries nothing, and is refused.
     *
     * @return list<TokenScope>
     */
    public function chosenScopes(): array
    {
        $kept = $this->getAttribute('scopes');
        if (! is_array($kept)) {
            return [TokenScope::Everything];
        }

        return array_values(array_filter(array_map(static fn (mixed $value): ?TokenScope => is_string($value) ? TokenScope::tryFrom($value) : null, $kept)));
    }

    /**
     * Whether this is a browser's session, signed in at the sign-in pages: the one type where a factor
     * is proven and that is listed as where its person is signed in.
     */
    public function isBrowser(): bool
    {
        return $this->type === SignInSessionType::Browser;
    }

    /**
     * The guards' user provider (D167): the one over the sign-in sessions.
     */
    #[\Override]
    public function getProviderName(): string
    {
        return self::PROVIDER;
    }

    /**
     * A session is named by its public id: the token's subject, and what the session guard keeps.
     */
    #[\Override]
    public function getAuthIdentifierName(): string
    {
        return 'public_id';
    }

    /**
     * The session's public id.
     */
    #[\Override]
    public function getAuthIdentifier(): string
    {
        return $this->public_id;
    }

    /**
     * A session has no password; the sign-in pages prove the person.
     */
    #[\Override]
    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    /**
     * A session has no password.
     */
    #[\Override]
    public function getAuthPassword(): string
    {
        return '';
    }

    /**
     * A session has no remember token: it lasts while it is used (SEC-21).
     */
    #[\Override]
    public function getRememberToken(): string
    {
        return '';
    }

    /**
     * A session keeps no remember token.
     *
     * @param  string  $value  The token Laravel offers; it is not kept.
     */
    #[\Override]
    public function setRememberToken(mixed $value): void {}

    /**
     * A session keeps no remember token, so none is named.
     */
    #[\Override]
    public function getRememberTokenName(): string
    {
        return '';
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
            'type' => SignInSessionType::class,
            'end_reason' => SignInSessionEnd::class,
            'password_proven_at' => 'immutable_datetime',
            'emailed_link_proven_at' => 'immutable_datetime',
            'authenticator_code_proven_at' => 'immutable_datetime',
            'passkey_proven_at' => 'immutable_datetime',
            'development_sign_in_proven_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'scopes' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The person it signs in: the permission function reads the caller's relationship to them
     * (docs/design.md PRM-15). A path names only a browser's session, which always names its person.
     *
     * @throws \LogicException For a link's session that stands for an address and no person.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id ?? throw new \LogicException('A session that stands for an address names no person, and no path names it.');
    }

    /**
     * The person a session of a type that always names one signs in.
     *
     * @throws \LogicException For a link's session that stands for an address and no person.
     */
    public function signedInPerson(): Person
    {
        return $this->person ?? throw new \LogicException('A session that stands for an address names no person.');
    }
}
