<?php

declare(strict_types=1);

namespace App\Services\Settings;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Services\Permissions\RoleGrantReader;
use App\Support\Permissions\PermissionHolderGrants;

/**
 * Who a write that follows the replacement of the master key may be made for (docs/design.md SEC-29,
 * SEC-64): a person who holds the global admin permission, since replacing the master key is a system
 * admin's. The one check of both one-offs of a replacement, the one that encrypts again and the one that
 * removes a value no key decrypts.
 */
final readonly class KeyReplacementAdmins
{
    /**
     * @param  RoleGrantReader  $grants  Who holds the global admin permission.
     */
    public function __construct(private RoleGrantReader $grants) {}

    /**
     * Why a write may not be made for a person, or null when it may.
     *
     * @param  Person  $person  The person named with `--for`.
     * @return ?string The reason, a sentence ending in a full stop.
     */
    public function refusalFor(Person $person): ?string
    {
        $admins = array_map(static fn (PermissionHolderGrants $holderGrants): int => $holderGrants->person->id, $this->grants->listHolders(Permission::SystemGlobalAdmin));

        return in_array($person->id, $admins, true) ? null : 'the person named holds no role with the global admin permission, and the master key is replaced for a system admin.';
    }
}
