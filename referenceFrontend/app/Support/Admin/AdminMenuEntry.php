<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\PermissionKey;

/**
 * One entry of the admin screens' menu: what it says, the route it opens, its group and where it stands
 * in it, and the permissions that offer it. Whether the person holds one is the API's answer
 * (readCurrentToken, the read of who is calling), asked once a request; the menu decides nothing itself (docs/design.md PRM-11).
 *
 *     (new AdminMenuEntry('People', 'admin.people.index', 20, PermissionKey::MembersPersonList))->in(AdminMenuGroup::People)
 */
final readonly class AdminMenuEntry
{
    /** What an entry drawn disabled says of itself, in a few words. */
    public const string NO_PERMISSION = 'You do not have permission for this page.';

    /** @var list<PermissionKey> The entry is offered to a person who holds any of these; empty, to every signed-in person. */
    public array $permissions;

    /** The group it stands in, which {@see in()} names; null for none named, which the menu draws under More. */
    public ?AdminMenuGroup $group;

    /**
     * Whether it is drawn for every person of the admin pages, disabled for one who holds none of its
     * permissions, in place of being left out ({@see disabledWithout()}).
     */
    public bool $disabledWithout;

    /** Whether it is drawn disabled for the person the menu is drawn for, as {@see AdminMenu::sectionsFor()} decides. */
    public bool $disabled;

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
        $this->group = null;
        $this->disabledWithout = false;
        $this->disabled = false;
    }

    /**
     * The same entry in a group.
     *
     * @param  AdminMenuGroup  $group  The group it stands in.
     */
    public function in(AdminMenuGroup $group): self
    {
        return clone ($this, ['group' => $group]);
    }

    /**
     * The same entry drawn for a person who holds none of its permissions, disabled, so that they learn
     * the page exists and can ask for it (docs/codingStandards.md, Pages).
     */
    public function disabledWithout(): self
    {
        return clone ($this, ['disabledWithout' => true]);
    }

    /**
     * The same entry as the menu draws it for a person who may not open it: disabled.
     */
    public function disabledFor(): self
    {
        return clone ($this, ['disabled' => true]);
    }

    /**
     * The group the menu draws it in: the one it names, or More for an entry that names none.
     */
    public function shownIn(): AdminMenuGroup
    {
        return $this->group ?? AdminMenuGroup::More;
    }

    /**
     * Whether the page of a route belongs to the entry: the route it opens, or a page under it, such as
     * one record of its list (`admin.people.show` under `admin.people.index`, `admin.jobs.show` under
     * `admin.jobs`). The menu opens the group that holds the page by it.
     *
     * @param  string  $routeName  The route of the page shown.
     */
    public function holdsRoute(string $routeName): bool
    {
        if ($routeName === $this->routeName) {
            return true;
        }
        $base = str_ends_with($this->routeName, '.index') ? substr($this->routeName, 0, -strlen('.index')) : $this->routeName;

        return str_starts_with($routeName, $base.'.');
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
