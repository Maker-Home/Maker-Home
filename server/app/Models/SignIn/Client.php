<?php

declare(strict_types=1);

namespace App\Models\SignIn;

use App\Contracts\AuditedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\SignIn\ClientService;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Laravel\Passport\Client as PassportClient;
use Laravel\Passport\Scope;

/**
 * A registered client (API-14, API-17, API-15): a frontend or an app that may send people
 * to the sign-in pages and exchange the code that comes back. Passport's own client, made a record:
 * audited, and named by a public id of ours, which is also its key, because Passport finds a client by
 * its key and the key is what a client sends as `client_id` (Passport's UUID would break the contract's
 * id pattern). Made, changed and removed only through {@see ClientService}.
 *
 * Every client registered is confidential, with a secret kept as its fingerprint and shown once (API-17:
 * the secret is long and random and made here, so it is kept and compared as a key's secret is, and
 * never under the slow hash a password gets, which would add nothing and could serve to tire the
 * server; a value kept under that slow hash matches no secret, and its client is registered again), and has the
 * authorization code and renewal grants and no other. The one exception is the client Passport issues
 * personal tokens through, which has the personal access grant alone and is never listed. Nobody is
 * asked to approve a client: a system admin registered it, so it skips the consent screen, which does
 * not exist. A client removed is revoked, never deleted, so the tokens that name it keep a client to
 * name; Passport refuses a revoked one everywhere.
 *
 * @property string $public_id The client's id, and its `client_id`.
 * @property string $name
 * @property string $secret The secret's fingerprint, the SHA-256 of it in hex.
 * @property ?string $provider
 * @property list<string> $redirect_uris The exact addresses it may send people back to.
 * @property list<string> $grant_types
 * @property bool $revoked Whether it was removed.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('oauth_clients', key: 'public_id', keyType: 'string', incrementing: false)]
final class Client extends PassportClient implements AuditedRecord, Referable
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The grants of a client a system admin registers. */
    public const array REGISTERED_GRANTS = ['authorization_code', 'refresh_token'];

    /** The grant of the client personal tokens are issued through. */
    public const string PERSONAL_ACCESS_GRANT = 'personal_access';

    /** The most redirect URIs a client has, its checkout addresses among them, which registerClient, changeClient and the command that adds a client refuse past. */
    public const int MOST_REDIRECT_URIS = 20;

    /**
     * Each column's audit class, but the public id's, which is the key. The secret is a hash, and is
     * named in the trail and never kept there.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'name' => AuditClass::Ordinary,
            'secret' => AuditClass::Secret,
            'provider' => AuditClass::Ordinary,
            'redirect_uris' => AuditClass::Ordinary,
            'grant_types' => AuditClass::Ordinary,
            'revoked' => AuditClass::Ordinary,
        ];
    }

    /**
     * Whether a secret presented is this client's, compared in constant time with the fingerprint kept.
     *
     * @param  string  $secret  The secret as it was sent.
     */
    public function secretMatches(#[\SensitiveParameter] string $secret): bool
    {
        $kept = $this->getAttributes()['secret'] ?? null;

        return is_string($kept) && $kept !== '' && $secret !== '' && hash_equals($kept, self::fingerprintOf($secret));
    }

    /**
     * The fingerprint a secret is kept as.
     *
     * @param  string  $secret  The secret.
     */
    public static function fingerprintOf(#[\SensitiveParameter] string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * The secret is kept as its fingerprint, never as Passport's slow hash; Passport's plain secret is
     * kept for the one moment it is shown, as Passport keeps it.
     *
     * @return Attribute<never, ?string>
     */
    #[\Override]
    protected function secret(): Attribute
    {
        return Attribute::make(
            set: function (?string $value): ?string {
                $this->plainSecret = $value;

                return $value === null ? null : self::fingerprintOf($value);
            },
        );
    }

    /**
     * A registered client is never asked to be approved (API-14): there is no consent screen.
     *
     * @param  list<Scope>  $scopes
     */
    #[\Override]
    public function skipsAuthorization(Authenticatable $user, array $scopes): bool
    {
        return true;
    }

    /**
     * Whether a client is one a system admin registered, as opposed to the one personal tokens are
     * issued through.
     */
    public function isRegistered(): bool
    {
        return in_array('authorization_code', $this->grant_types, true);
    }

    /**
     * Whether a value has the shape of a client's id, so that Passport looks it up.
     *
     * @param  string|int  $value  What a client sent as `client_id`; a number names no client.
     */
    #[\Override]
    protected function isValidUniqueId(mixed $value): bool
    {
        return is_string($value) && PublicId::fromText($value) instanceof PublicId;
    }

    /**
     * The columns' PHP types, beside Passport's own.
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'revoked' => 'boolean',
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
     * The name a reference gives it: its name.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->name;
    }
}
