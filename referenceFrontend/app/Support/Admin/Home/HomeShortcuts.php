<?php

declare(strict_types=1);

namespace App\Support\Admin\Home;

use App\Support\Admin\AdminMenu;

/**
 * The shortcuts of the admin's home (QUE-1), fed by service providers as the
 * menu is ({@see AdminMenu}): each area's service provider adds its own, and nobody edits the page.
 *
 *     $this->callAfterResolving(HomeShortcuts::class, static function (HomeShortcuts $shortcuts): void {
 *         $shortcuts->add(new HomeShortcut('Add a person', 'admin.people.create', 20, 'createPerson', 'user'));
 *     });
 *
 * One instance lives for the application. Every shortcut is drawn, and one whose permission the person does not
 * hold, as the read of who is calling answers, is drawn disabled (`codingStandards.md`, Pages), so a shortcut
 * costs no call. Two shortcuts may not open the same route.
 */
final class HomeShortcuts
{
    /** @var array<string, HomeShortcut> The shortcuts, by the route each opens. */
    private array $shortcuts = [];

    /**
     * Add a shortcut.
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
     * Every shortcut, in its order.
     *
     * @return list<HomeShortcut>
     */
    public function all(): array
    {
        $all = array_values($this->shortcuts);
        usort($all, static fn (HomeShortcut $first, HomeShortcut $second): int => [$first->position, $first->label] <=> [$second->position, $second->label]);

        return $all;
    }
}
