<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\PermissionKey;

/**
 * One entry of the admin screens' menu: what it says, the route it opens, where it stands, and the
 * permissions that offer it. Whether the person holds one is the API's answer (listPersonPermissions),
 * asked once a request; the menu decides nothing itself (docs/design.md PRM-11).
 */
final readonly class AdminMenuEntry
{
    /** @var list<PermissionKey> The entry is offered to a person who holds any of these; empty, to every signed-in person. */
    public array $permissions;

    /**
     * @param  string  $label  What the menu says, in the project's words.
     * @param  string  $routeName  The named route it opens, which takes no parameters.
     * @param  int  $position  Where it stands: lower first, and entries at one position by label.
     * @param  PermissionKey  ...$permissions  The permissions its screen's operations ask for: the entry is
     *                                         offered to a person the API says holds any of them. None for
     *                                         an entry offered to everyone signed in.
     */
    public function __construct(
        public string $label,
        public string $routeName,
        public int $position,
        PermissionKey ...$permissions,
    ) {
        $this->permissions = array_values($permissions);
    }

    /**
     * Whether the entry is offered to a person.
     *
     * @param  \Closure(PermissionKey): bool  $holds  Whether the person holds a permission, as the API says.
     */
    public function isOfferedTo(\Closure $holds): bool
    {
        if ($this->permissions === []) {
            return true;
        }
        foreach ($this->permissions as $permission) {
            if ($holds($permission)) {
                return true;
            }
        }

        return false;
    }
}
