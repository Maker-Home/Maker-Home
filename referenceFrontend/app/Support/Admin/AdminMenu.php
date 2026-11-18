<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\PermissionKey;

/**
 * The admin screens' menu, fed by service providers: each admin screen's package adds its own entry, in
 * its group, in its own service provider, and nobody edits the layout or a list (docs/design.md section 13).
 *
 *     $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
 *         $menu->add((new AdminMenuEntry('People', 'admin.people.index', 20, PermissionKey::MembersPersonList))->in(AdminMenuGroup::People));
 *     });
 *
 * One instance lives for the application; the admin layout reads {@see sectionsFor()}, which leaves out
 * an entry whose permission the person does not hold, as the API answers (App\Services\Admin\CurrentPerson),
 * and draws what is left in groups. Two entries may not open the same route.
 */
final class AdminMenu
{
    /** The most entries a person is offered that are still drawn as one flat list, with no group. */
    public const int FLAT_MOST = 8;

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

    /**
     * The menu as a person is shown it: the entries they are offered, and those drawn disabled for a
     * person who may not open them ({@see AdminMenuEntry::disabledWithout()}), the ones that stand alone first,
     * then each group in its order with its entries by position. A group left with one entry is drawn as
     * that entry alone, with no heading, and a person offered {@see FLAT_MOST} entries or fewer in all is
     * given one flat list, in the same order. The group that holds the page shown is open; when none
     * does, the group that opens by default is, and the rest are closed.
     *
     * @param  \Closure(PermissionKey): bool  $holds  Whether the person holds a permission, as the API answers.
     * @param  ?string  $routeName  The route of the page shown; null for a page with no named route.
     * @return list<AdminMenuSection>
     */
    public function sectionsFor(\Closure $holds, ?string $routeName): array
    {
        $offered = [];
        foreach ($this->entries() as $entry) {
            if ($entry->isOfferedTo($holds)) {
                $offered[] = $entry;
            } elseif ($entry->disabledWithout) {
                $offered[] = $entry->disabledFor();
            }
        }
        usort($offered, static fn (AdminMenuEntry $first, AdminMenuEntry $second): int => [$first->shownIn()->order(), $first->position, $first->label] <=> [$second->shownIn()->order(), $second->position, $second->label]);
        if (count($offered) <= self::FLAT_MOST) {
            return $offered === [] ? [] : [new AdminMenuSection(null, $offered)];
        }
        /** @var array<string, list<AdminMenuEntry>> $byGroup */
        $byGroup = [];
        foreach ($offered as $entry) {
            $byGroup[$entry->shownIn()->value][] = $entry;
        }
        $holdsPage = static fn (array $entries): bool => $routeName !== null && array_any($entries, static fn (AdminMenuEntry $entry): bool => $entry->holdsRoute($routeName));
        $headed = array_filter(array_keys($byGroup), static fn (string $group): bool => $group !== AdminMenuGroup::Alone->value && count($byGroup[$group]) > 1);
        $pageIsHeaded = array_any($headed, static fn (string $group): bool => $holdsPage($byGroup[$group]));
        $sections = [];
        foreach ($byGroup as $group => $entries) {
            if (! in_array($group, $headed, true)) {
                $sections[] = new AdminMenuSection(null, $entries);

                continue;
            }
            $shown = AdminMenuGroup::from($group);
            $open = $pageIsHeaded ? $holdsPage($entries) : $shown->opensByDefault();
            $sections[] = new AdminMenuSection($shown, $entries, $open);
        }

        return $sections;
    }
}
