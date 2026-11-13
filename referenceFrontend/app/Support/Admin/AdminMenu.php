<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\PermissionKey;

/**
 * The admin screens' menu, fed by service providers: each admin screen's package adds its own entry
 * in its own service provider, and nobody edits the layout or a list (docs/design.md section 13).
 *
 *     $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
 *         $menu->add(new AdminMenuEntry('People', 'admin.people.index', 20, PermissionKey::MembersPersonList));
 *     });
 *
 * One instance lives for the application; the admin layout reads {@see entriesFor()}, which leaves out
 * an entry whose permission the person does not hold, as the API answers (App\Services\Admin\CurrentPerson).
 * Two entries may not open the same route.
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

    /**
     * The entries a person is offered, in the order the menu shows them: an entry that names
     * permissions only when the person holds one of them. The question is asked only for an entry that names one.
     *
     * @param  \Closure(PermissionKey): bool  $holds  Whether the person holds a permission, as the API answers.
     * @return list<AdminMenuEntry>
     */
    public function entriesFor(\Closure $holds): array
    {
        return array_values(array_filter(
            $this->entries(),
            static fn (AdminMenuEntry $entry): bool => $entry->isOfferedTo($holds),
        ));
    }
}
