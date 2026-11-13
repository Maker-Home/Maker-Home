<?php

declare(strict_types=1);

namespace Tests\Support\Permissions;

use App\Contracts\Permissions\KeyPermissions;
use App\Enums\Catalogue\Permission;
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
}
