<?php

declare(strict_types=1);

namespace Tests\Support\Permissions;

use App\Contracts\Permissions\KeyPermissions;
use App\Enums\Catalogue\Permission;
use App\Support\Permissions\KeyHolding;
use App\Support\PublicId;

/**
 * What keys hold, as a test says: a key's id to its permissions. A key not named holds nothing.
 */
final readonly class FixedKeyPermissions implements KeyPermissions
{
    /**
     * @param  array<string, list<Permission>>  $held  A key's public id to what it was given.
     */
    public function __construct(private array $held) {}

    /**
     * What the key was given.
     *
     * @param  PublicId  $integrationKeyId  The key's id.
     * @return list<Permission>
     */
    #[\Override]
    public function heldBy(PublicId $integrationKeyId): array
    {
        return $this->held[$integrationKeyId->value] ?? [];
    }

    /**
     * What the key was given, for every record.
     *
     * @param  PublicId  $integrationKeyId  The key's id.
     */
    #[\Override]
    public function holdingOf(PublicId $integrationKeyId): KeyHolding
    {
        return KeyHolding::everyRecord($this->heldBy($integrationKeyId));
    }

    /**
     * What each key was given, for every record.
     *
     * @param  list<PublicId>  $integrationKeyIds  The keys' ids.
     * @return array<string, KeyHolding>
     */
    #[\Override]
    public function holdingsOf(array $integrationKeyIds): array
    {
        $holdings = [];
        foreach ($integrationKeyIds as $integrationKeyId) {
            $holdings[$integrationKeyId->value] = $this->holdingOf($integrationKeyId);
        }

        return $holdings;
    }
}
