<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * The admin screens' menu, fed by service providers: each admin screen's package adds its own entry
 * in its own service provider, and nobody edits the layout or a list (docs/design.md section 13).
 *
 *     $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
 *         $menu->add(new AdminMenuEntry('Queues', 'admin.queues', 20));
 *     });
 *
 * One instance lives for the application; the admin layout reads {@see entries()}. Two entries may not
 * open the same route.
 */
final class AdminMenu
{
    /** @var array<string, AdminMenuEntry> The entries, by the route each opens. */
    private array $entries = [];

    /**
     * Add an entry.
     *
     * @param  AdminMenuEntry  $entry  The entry.
     *
     * @throws \LogicException When another entry already opens its route.
     */
    public function add(AdminMenuEntry $entry): void
    {
        if (isset($this->entries[$entry->routeName])) {
            throw new \LogicException("Two admin menu entries open the route {$entry->routeName}.");
        }
        $this->entries[$entry->routeName] = $entry;
    }

    /**
     * The entries in the order the menu shows them.
     *
     * @return list<AdminMenuEntry>
     */
    public function entries(): array
    {
        $entries = array_values($this->entries);
        usort($entries, static fn (AdminMenuEntry $first, AdminMenuEntry $second): int => [$first->position, $first->label] <=> [$second->position, $second->label]);

        return $entries;
    }
}
