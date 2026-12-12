<?php

declare(strict_types=1);

namespace App\Models\IntegrationKeys;

use App\Contracts\AuditedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Hardware\Hardware;
use App\Models\SignIn\Client;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Audit\AuditReference;
use App\Support\IntegrationKeys\AllowedNetworks;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An integration key (docs/design.md API-22, API-17, PRM-12): a named credential for something that is
 * not a person. Made, changed, replaced, revoked, found and listed only through
 * {@see IntegrationKeyService}.
 *
 * The key's text is `mhk_<short id>_<secret>`. The record keeps the short id, by which a presented key is
 * found, and the secret's SHA-256 hash, a secret to the audit trail, which says only that it changed. It
 * is live while it is not revoked and its end, if it has one, is still to come. Its type follows from
 * its permissions and is not stored. A stored permission the catalogue no longer holds is left out of
 * what it was given, so such a key holds less and never more; a renamed permission is a migration of
 * the column. A frontend's key that holds the mark of a first-party frontend names the one registered
 * client it serves, set when it is made and never changed; no other key names one (API-17, API-13).
 * A key made for a piece of hardware, a device's key, names it, set when it is made and kept when it is
 * replaced; that is data the key's holdings and the access check read, and its type is still told from
 * its permissions (HW-3).
 *
 * Where it may be used from is its allowed networks ({@see AllowedNetworks()}), null for anywhere.
 *
 * @property int $id
 * @property string $public_id
 * @property string $short_code The short id in the key's text.
 * @property string $name What the admin called it.
 * @property list<string> $permissions The catalogue keys of what it was given.
 * @property string $secret_hash The SHA-256 of the secret, in hexadecimal.
 * @property ?CarbonImmutable $expires_at When it stops working; null for no end.
 * @property ?int $heartbeat_interval_seconds How often it is expected to call at least; null for no expectation.
 * @property string $made_by_person The public id of the person who made it or last replaced it.
 * @property ?string $client_id The public id of the client a marked frontend's key serves; null for any other key.
 * @property ?CarbonImmutable $revoked_at When it was revoked; null while it is not.
 * @property ?int $hardware_id The hardware it is tied to, a device's key; null for any other key.
 * @property ?array<string, mixed> $allowed_networks Where it may be used from, as {@see AllowedNetworks::toStored()} writes it; null for anywhere.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('integration_keys')]
#[Fillable(['short_code', 'name', 'permissions', 'secret_hash', 'expires_at', 'heartbeat_interval_seconds', 'made_by_person', 'client_id', 'revoked_at', 'hardware_id', 'allowed_networks'])]
final class IntegrationKey extends Model implements AuditedRecord, Referable
{
    use Audited;
    use HasPublicId;

    /**
     * How a moment is given to the database: with its microseconds and its offset, so the session's own
     * time zone cannot shift it and the columns' precision is kept.
     */
    public const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * The format the model writes its moments in.
     */
    #[\Override]
    public function getDateFormat(): string
    {
        return self::MOMENT_FORMAT;
    }

    /**
     * Each column's audit class: the secret's hash is a secret, so the trail never holds it (AUD-9).
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'short_code' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'permissions' => AuditClass::Ordinary,
            'secret_hash' => AuditClass::Secret,
            'expires_at' => AuditClass::Ordinary,
            'heartbeat_interval_seconds' => AuditClass::Ordinary,
            'made_by_person' => AuditClass::Ordinary,
            'client_id' => AuditClass::Ordinary,
            'revoked_at' => AuditClass::Ordinary,
            'hardware_id' => AuditClass::Ordinary,
            'allowed_networks' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the client a marked frontend's key serves, by its id, which
     * is also its key, and the hardware a device's key is tied to.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['client_id' => AuditReference::toRecord(Client::class), 'hardware_id' => AuditReference::toRecord(Hardware::class)];
    }

    /**
     * What it was given, as the catalogue's cases, in the order given, leaving out a value the catalogue
     * no longer holds.
     *
     * @return list<Permission>
     */
    public function listGrantedPermissions(): array
    {
        $given = [];
        foreach ($this->permissions as $value) {
            $permission = Permission::tryFrom($value);
            if ($permission !== null) {
                $given[] = $permission;
            }
        }

        return $given;
    }

    /**
     * What it is for, as its permissions say (API-17).
     *
     * @throws \LogicException When its permissions fit no type, which making a key never allows.
     */
    public function type(): IntegrationKeyType
    {
        return IntegrationKeyType::of($this->listGrantedPermissions())
            ?? throw new \LogicException('A key\'s permissions fit no type: the frontend\'s permission is held alone or with the mark.');
    }

    /**
     * Where it may be used from, as stored (API-22, SEC-60); null for anywhere.
     */
    public function allowedNetworks(): ?AllowedNetworks
    {
        return AllowedNetworks::fromStored($this->allowed_networks);
    }

    /**
     * Whether it works at a moment: not revoked, and not past its end.
     *
     * @param  CarbonImmutable  $now  The moment.
     */
    public function isLiveAt(CarbonImmutable $now): bool
    {
        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->greaterThan($now));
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
            'permissions' => 'array',
            'heartbeat_interval_seconds' => 'integer',
            'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'hardware_id' => 'integer',
            'allowed_networks' => 'array',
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
     * The name a reference gives it.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->name;
    }
}
