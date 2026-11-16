<?php

declare(strict_types=1);

namespace App\Support\Admin\Home;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;

/**
 * The shortcuts of the admin's home (docs/design.md QUE-1, D262), fed by service providers as the
 * menu is ({@see AdminMenu}): each area's service provider adds its own, and nobody edits the page.
 *
 *     $this->callAfterResolving(HomeShortcuts::class, static function (HomeShortcuts $shortcuts): void {
 *         $shortcuts->add(new HomeShortcut('Find a person', 'admin.people.index', 10, PermissionKey::MembersPersonList, 'search'));
 *     });
 *
 * One instance lives for the application. The home draws {@see for()}, which leaves out a shortcut whose
 * permission the person does not hold, as the read of who is calling answers, so a shortcut costs no
 * call. Two shortcuts may not open the same route.
 */
final class HomeShortcuts
{
    /** @var array<string, HomeShortcut> The shortcuts, by the route each opens. */
    private array $shortcuts = [];

    /**
     * Add a shortcut.
     *
     * @param  HomeShortcut  $shortcut  The shortcut.
     *
     * @throws \LogicException When another shortcut already opens its route.
     */
    public function add(HomeShortcut $shortcut): void
    {
        if (isset($this->shortcuts[$shortcut->routeName])) {
            throw new \LogicException("Two shortcuts of the admin's home open the route {$shortcut->routeName}.");
        }
        $this->shortcuts[$shortcut->routeName] = $shortcut;
    }

    /**
     * The shortcuts a person is drawn, in their order.
     *
     * @param  \Closure(PermissionKey): bool  $holds  Whether the person holds a permission, as the API answers.
     * @return list<HomeShortcut>
     */
    public function for(\Closure $holds): array
    {
        $shown = array_values(array_filter($this->shortcuts, static fn (HomeShortcut $shortcut): bool => $holds($shortcut->permission)));
        usort($shown, static fn (HomeShortcut $first, HomeShortcut $second): int => [$first->position, $first->label] <=> [$second->position, $second->label]);

        return $shown;
    }
}
