<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\PermissionKey;

/**
 * One entry of the admin screens' menu: what it says, the route it opens, its group, whether its group
 * marks it as one most come for, and what its screen's own read asks, which offers it: the operations it reads by, and where the
 * read also asks a permission no operation asks as its own (`x-alsoAsks`), that permission, as data. The
 * entry is enabled exactly where the page's read answers the person. Whether the person may call one is
 * the permission the generated client states for it, held as the API answers (readCurrentToken, the read
 * of who is calling), asked once a request; the menu decides nothing itself (docs/design.md PRM-11).
 *
 *     (new AdminMenuEntry('Sessions', 'admin.sessions.index', 'readSessionNeighbors'))->in(AdminMenuGroup::Programs)->marked()
 *
 * Inside its group it stands by its label, the marked ones first (docs/design.md ADM-22).
 */
final readonly class AdminMenuEntry
{
    /** @var list<PermissionKey|string> The entry is offered to a person who may call any of these operations, or holds any of these permissions, and drawn disabled for any other; empty, offered to every signed-in person. */
    public array $operations;

    /** The group it stands in, which {@see in()} names; null for none named, which the menu draws under More. */
    public ?AdminMenuGroup $group;

    /** Whether its group marks it as one most come for: it stands first in the group and is drawn in the kit's marked colour ({@see marked()}). */
    public bool $marked;

    /** The part of its page the entry opens at, which a menu writes after `#` in its address ({@see at()}); null for the top of the page. */
    public ?string $fragment;

    /** Whether it is drawn disabled for the person the menu is drawn for, as {@see AdminMenu::sectionsFor()} decides. */
    public bool $disabled;

    /**
     * @param  string  $label  What the menu says, in the project's words.
     * @param  string  $routeName  The named route it opens, which takes no parameters.
     * @param  PermissionKey|string  ...$operations  What its screen's read asks: the operations it reads by,
     *                                               by id, or a permission the read also asks that no
     *                                               operation asks as its own. The entry is offered to a
     *                                               person who may make any of them. None for an entry
     *                                               offered to everyone signed in.
     */
    public function __construct(
        public string $label,
        public string $routeName,
        PermissionKey|string ...$operations,
    ) {
        $this->operations = array_values($operations);
        $this->group = null;
        $this->fragment = null;
        $this->marked = false;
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
     * The same entry marked by its group as one most come for, as Programs marks Programs and Sessions:
     * it stands first in the group, with the other marked ones by label, and is drawn in the kit's marked
     * colour (docs/design.md ADM-22).
     */
    public function marked(): self
    {
        return clone ($this, ['marked' => true]);
    }

    /**
     * The same entry opening its page at one part of it, as Personal access tokens opens Where you are
     * signed in at the card of the person's tokens.
     *
     * @param  string  $fragment  The id of the element of the page it opens at.
     */
    public function at(string $fragment): self
    {
        return clone ($this, ['fragment' => $fragment]);
    }

    /**
     * The same entry as the menu draws it for a person who may call none of its operations: disabled, so
     * that they learn the page exists and can ask for it (docs/codingStandards.md, Pages).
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
     * @param  \Closure(PermissionKey|string): bool  $mayCall  Whether the person may call an operation, by its id, or holds a permission.
     */
    public function isOfferedTo(\Closure $mayCall): bool
    {
        if ($this->operations === []) {
            return true;
        }
        foreach ($this->operations as $operation) {
            if ($mayCall($operation)) {
                return true;
            }
        }

        return false;
    }
}
