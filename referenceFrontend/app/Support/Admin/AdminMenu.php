<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\PermissionKey;

/**
 * The admin screens' menu, fed by service providers: each admin screen's package adds its own entry, in
 * its group, in its own service provider, and nobody edits the layout or a list (docs/design.md section 13).
 *
 *     $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
 *         $menu->add((new AdminMenuEntry('Sessions', 'admin.sessions.index', 'readSessionNeighbors'))->in(AdminMenuGroup::Programs)->marked());
 *     });
 *
 * The menu stands in one order (docs/design.md ADM-22): the groups in theirs ({@see AdminMenuGroup::order()}),
 * and inside a group the entries its group marks first, then the rest, each part by label, as a person
 * reads it: case aside, and a number by its value. No entry carries a position.
 *
 * One instance lives for the application; the admin layout reads {@see sectionsFor()}, which gives every
 * entry, in its group, and draws disabled an entry whose operations the person may call none of, as the API
 * answers (App\Services\Admin\CurrentPerson), so they learn the page exists and can ask for it
 * (docs/codingStandards.md, Pages). The search's Go to lines read {@see entriesFor()}, the entries the
 * person is offered. Two entries may not open the same route.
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
     * The entries in the order the menu shows them: by group, the marked first, then by label.
     *
     * @return list<AdminMenuEntry>
     */
    public function entries(): array
    {
        $entries = array_values($this->entries);
        usort($entries, self::compare(...));

        return $entries;
    }

    /**
     * The entries a person is offered, in the order the menu shows them: an entry that names
     * operations only when the person may call one of them. The question is asked only for an entry that names one.
     *
     * @param  \Closure(PermissionKey|string): bool  $holds  Whether the person may call an operation, by its id, or holds a permission.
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
     * The entries of one group that name no operation, in the order the menu shows them: the ones offered
     * to everyone signed in. It asks nobody anything, so a page that reads nothing from the API draws them,
     * as the account menu draws the Developer group's (docs/design.md section 5.4).
     *
     * @param  AdminMenuGroup  $group  The group.
     * @return list<AdminMenuEntry>
     */
    public function entriesForEveryoneIn(AdminMenuGroup $group): array
    {
        return array_values(array_filter(
            $this->entries(),
            static fn (AdminMenuEntry $entry): bool => $entry->shownIn() === $group && $entry->operations === [],
        ));
    }

    /**
     * The menu as a person is shown it: every entry, an entry whose operations the person may call none of
     * drawn disabled ({@see AdminMenuEntry::disabledFor()}) and an entry that names none never; the ones
     * that stand alone first, then each group in its order with its entries in theirs ({@see entries()}). A group of one
     * entry is drawn as that entry alone, with no heading. The group that holds the page shown is open;
     * when none does, the group that opens by default is, and the rest are closed.
     *
     * @param  \Closure(PermissionKey|string): bool  $holds  Whether the person may call an operation, by its id, or holds a permission.
     * @param  ?string  $routeName  The route of the page shown; null for a page with no named route.
     * @return list<AdminMenuSection>
     */
    public function sectionsFor(\Closure $holds, ?string $routeName): array
    {
        $drawn = array_map(
            static fn (AdminMenuEntry $entry): AdminMenuEntry => $entry->isOfferedTo($holds) ? $entry : $entry->disabledFor(),
            $this->entries(),
        );
        /** @var array<string, list<AdminMenuEntry>> $byGroup */
        $byGroup = [];
        foreach ($drawn as $entry) {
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

    /**
     * The order of two entries in the menu: by group, then the marked one first, then by label, as a
     * person reads it, letter by letter with a space before every letter ({@see strcasecmp()}), so "API keys" stands before "Apps" and "Payment settings" before "Payments".
     *
     * @param  AdminMenuEntry  $first  The one entry.
     * @param  AdminMenuEntry  $second  The other.
     */
    private static function compare(AdminMenuEntry $first, AdminMenuEntry $second): int
    {
        return [$first->shownIn()->order(), ! $first->marked] <=> [$second->shownIn()->order(), ! $second->marked]
            ?: strcasecmp($first->label, $second->label);
    }
}
