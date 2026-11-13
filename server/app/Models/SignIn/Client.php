<?php

declare(strict_types=1);

namespace App\Models\SignIn;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\SignIn\ClientService;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Laravel\Passport\Client as PassportClient;
use Laravel\Passport\Scope;

/**
 * A registered client (docs/design.md API-14, API-17, D167): a frontend or an app that may send people
 * to the sign-in pages and exchange the code that comes back. Passport's own client, made a record:
 * audited, and named by a public id of ours, which is also its key, because Passport finds a client by
 * its key and the key is what a client sends as `client_id` (Passport's UUID would break the contract's
 * id pattern). Made, changed and removed only through {@see ClientService}.
 *
 * Every client registered is confidential, with a secret kept as a hash and shown once, and has the
 * authorization code and renewal grants and no other. The one exception is the client Passport issues
 * personal tokens through, which has the personal access grant alone and is never listed. Nobody is
 * asked to approve a client: a system admin registered it, so it skips the consent screen, which does
 * not exist. A client removed is revoked, never deleted, so the tokens that name it keep a client to
 * name; Passport refuses a revoked one everywhere.
 *
 * @property string $public_id The client's id, and its `client_id`.
 * @property string $name
 * @property string $secret The secret's hash.
 * @property ?string $provider
 * @property list<string> $redirect_uris The exact addresses it may send people back to.
 * @property list<string> $grant_types
 * @property bool $revoked Whether it was removed.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('oauth_clients', key: 'public_id', keyType: 'string', incrementing: false)]
final class Client extends PassportClient implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The grants of a client a system admin registers. */
    public const array REGISTERED_GRANTS = ['authorization_code', 'refresh_token'];

    /** The grant of the client personal tokens are issued through. */
    public const string PERSONAL_ACCESS_GRANT = 'personal_access';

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
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * A registered client is never asked to be approved (API-14): there is no consent screen.
     *
     * @param  Authenticatable  $user  The sign-in session.
     * @param  list<Scope>  $scopes  The scopes asked for.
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
}
