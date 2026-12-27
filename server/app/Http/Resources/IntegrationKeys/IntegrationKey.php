<?php

declare(strict_types=1);

namespace App\Http\Resources\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyState;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Http\Resources\Reference;
use App\Models\IntegrationKeys\IntegrationKey as IntegrationKeyRecord;
use App\Services\IntegrationKeys\KeyUnusualUses;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\IntegrationKeys\KeyHealthDetails;
use App\Support\IntegrationKeys\KeyStatus;
use App\Support\PublicId;

/**
 * An integration key, as the API gives it (API-22, INT-14, PRM-8): never with its text,
 * which is shown once, when it is made or replaced. Whether it is accepted, what it is for, what it holds, whether it
 * has outlived its maker and its recent unusual uses are worked out when
 * asked, by the server, so a screen shows them and decides none of them. Its maker is named whole or not
 * at all (SEC-10). A first-party frontend's key is shown as one, with the client it serves (API-17,
 * API-13), so a key that passes on sign-ins and has outlived its maker is seen for what it is. What the
 * program that last called with it said of itself is shown as it was stated.
 */
#[Example(['id' => 'Bs5kD8tL', 'publicId' => 'Hn6bT2sW', 'name' => 'Front door reader', 'permissions' => ['access.access.check'], 'expiresAt' => null, 'createdAt' => '2030-01-15T14:05:00Z', 'lastUsedAt' => '2030-05-04T18:29:50Z', 'heartbeatIntervalSeconds' => 60, 'quiet' => false, 'revokedAt' => null, 'state' => 'working', 'type' => 'general', 'grantedPermissions' => ['access.access.check'], 'outlivesMaker' => false, 'firstParty' => false, 'clientId' => null, 'clientName' => 'makerhome-reader', 'clientVersion' => '1.6.2'])]
final readonly class IntegrationKey
{
    /**
     * @param  PublicId  $id  The key's id.
     * @param  string  $publicId  The short public id that is part of the key, so that a key can be named in a list or a log without being shown.
     * @param  string  $name  What it is called.
     * @param  list<Permission>  $permissions  What it was given.
     * @param  ?\DateTimeInterface  $expiresAt  When the key stops working; null for a key with no end date (PRM-12).
     * @param  ?Reference  $madeBy  The person who made the key, or last replaced it: a replacement makes the replacer its maker (PRM-12). Answered as the person kept where they were merged into another record, and null where they are gone or the caller is not signed in.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?\DateTimeInterface  $lastUsedAt  When the key last called (INT-14); null where it never has.
     * @param  ?int  $heartbeatIntervalSeconds  Its pace, in seconds: set where the key is expected to call at least this often; null where no pace is set.
     * @param  bool  $quiet  True where the key is expected to call and has not. Derived.
     * @param  ?\DateTimeInterface  $revokedAt  When it was revoked; null while it is not.
     * @param  IntegrationKeyState  $state  Whether the key is accepted now. Derived.
     * @param  IntegrationKeyType  $type  What the key is for, from what it was given. A frontend's key is shown by a frontend on every call, so revoking or replacing it stops that frontend until it is given the new value (API-17). Derived.
     * @param  list<Permission>  $grantedPermissions  The permissions the key holds at this moment: for a key given chosen permissions, what it was given, whatever becomes of its maker (PRM-12). Empty where the key is not working. Derived.
     * @param  bool  $outlivesMaker  True where the key is working and its maker is gone, suspended or without some permission the key was given (PRM-8). False for a key that is revoked or past its end, which has outlived nobody. Derived.
     * @param  list<KeyUnusualUse>  $unusualUses  The recent unusual uses counted about the key, the newest first: a call from a new address, a day far above its norm (SEC-28).
     * @param  bool  $firstParty  True where the key is a first-party frontend's: a frontend's key that holds `system.signIn.pass`, so the frontend that holds it may pass on what a person typed to sign in, to prove it is them, or to change how they sign in (API-13). Derived.
     * @param  ?PublicId  $clientId  The registered client a first-party frontend's key serves, set when it was made and never changed; null for every other key. The client's removal revokes the key (API-17).
     * @param  ?string  $clientName  The name of the program that made the key's last call, as the call stated it, the first product of its `User-Agent`; null where it stated none that fits, or the key never called. Text the caller chose: shown as it is, and never a judgment of the program. Stamped with the last call, at most once a minute.
     * @param  ?string  $clientVersion  The version that program stated beside its name; null where it stated none, or no name.
     * @param  ?KeyAllowedNetworks  $allowedNetworks  Where the key may be used from; a call from anywhere else is refused with addressNotAllowed. Null where it may be used from anywhere.
     * @param  ?KeyHardware  $hardware  The piece of hardware the key is tied to, a device's key, whose calls are that device's and whose holdings it narrows; null for a key tied to none. Kept when the key is replaced, and named on a revoked key too.
     */
    public function __construct(
        public PublicId $id,
        public string $publicId,
        public string $name,
        #[AtMost(Permission::class)] public array $permissions,
        public ?\DateTimeInterface $expiresAt,
        #[References('person')] public ?Reference $madeBy,
        public \DateTimeInterface $createdAt,
        #[Derived] public ?\DateTimeInterface $lastUsedAt,
        public ?int $heartbeatIntervalSeconds,
        #[Derived] public bool $quiet,
        public ?\DateTimeInterface $revokedAt,
        #[Derived] public IntegrationKeyState $state,
        public IntegrationKeyType $type,
        #[Derived] #[AtMost(Permission::class)] public array $grantedPermissions,
        #[Derived] public bool $outlivesMaker,
        #[Derived] #[AtMost(KeyUnusualUses::MOST)] public array $unusualUses,
        public bool $firstParty,
        public ?PublicId $clientId,
        #[Derived] public ?string $clientName,
        #[Derived] public ?string $clientVersion,
        public ?KeyAllowedNetworks $allowedNetworks,
        public ?KeyHardware $hardware,
    ) {}

    /**
     * The answer for a key.
     *
     * @param  IntegrationKeyRecord  $key  The key, saved.
     * @param  KeyHealthDetails  $health  When it last called and whether it is quiet.
     * @param  KeyStatus  $standing  Whether it is accepted, what it holds, and whether it outlives its maker.
     * @param  ?Reference  $madeBy  Its maker, where the caller is signed in or is an integration key.
     * @param  list<KeyUnusualUse>  $unusualUses  Its recent unusual uses, the newest first.
     * @param  ?KeyHardware  $hardware  The piece of hardware it is tied to; null for none.
     *
     * @throws \LogicException When the client the key names has an id of a shape no client is given.
     */
    public static function of(IntegrationKeyRecord $key, KeyHealthDetails $health, KeyStatus $standing, ?Reference $madeBy, array $unusualUses, ?KeyHardware $hardware = null): self
    {
        $networks = $key->allowedNetworks();

        return new self(
            $key->publicId(),
            $key->short_code,
            $key->name,
            $key->listGrantedPermissions(),
            $key->expires_at,
            $madeBy,
            $key->created_at,
            $health->lastUsedAt,
            $key->heartbeat_interval_seconds,
            $health->quiet,
            $key->revoked_at,
            $standing->state,
            $key->type(),
            $standing->granted,
            $standing->outlivesMaker,
            $unusualUses,
            IntegrationKeyType::marked($key->listGrantedPermissions()),
            $key->client_id === null ? null : self::clientIdOf($key->client_id),
            $health->clientName,
            $health->clientVersion,
            $networks === null ? null : KeyAllowedNetworks::of($networks),
            $hardware,
        );
    }

    /**
     * A client's public id as the key records it.
     *
     * @param  string  $clientId  The id.
     *
     * @throws \LogicException When it is not of the shape a public id has.
     */
    private static function clientIdOf(string $clientId): PublicId
    {
        $id = PublicId::fromText($clientId);
        if (! $id instanceof PublicId) {
            throw new \LogicException('A key names a client by the public id it is registered under.');
        }

        return $id;
    }
}
