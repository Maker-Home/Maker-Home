<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\Enums\PortalMenuPlace;
use App\Services\Portal\PortalPerson;

/**
 * The member's menu, fed by service providers: each portal package adds its own entries in its own
 * service provider, at the position the build gives it and in the place it says, and nobody edits the
 * layout or a list (docs/design.md section 12).
 *
 *     $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
 *         $menu->add((new PortalMenuEntry('Profile', 'portal.profile', 10))->in(PortalMenuPlace::Account));
 *     });
 *
 * One instance lives for the application. The member's layout reads {@see barFor()}, the entries along
 * the top with the bar's groups, and {@see accountFor()}, the entries of the account menu; each leaves
 * out an entry whose page is not for the person. Two entries may not open the same route.
 */
final class PortalMenu
{
    /** @var array<string, PortalMenuEntry> The entries, by the route each opens. */
    private array $entries = [];

    /**
     * Add an entry.
     *
     * @param  PortalMenuEntry  $entry  The entry.
     *
     * @throws \LogicException When another entry already opens its route.
     */
    public function add(PortalMenuEntry $entry): void
    {
        if (isset($this->entries[$entry->routeName])) {
            throw new \LogicException("Two portal menu entries open the route {$entry->routeName}.");
        }
        $this->entries[$entry->routeName] = $entry;
    }

    /**
     * The entries in the order their place shows them.
     *
     * @return list<PortalMenuEntry>
     */
    public function entries(): array
    {
        $entries = array_values($this->entries);
        usort($entries, static fn (PortalMenuEntry $first, PortalMenuEntry $second): int => [$first->position, $first->label] <=> [$second->position, $second->label]);

        return $entries;
    }

    /**
     * The entries the signed-in person is offered, in order.
     *
     * @param  ?PortalPerson  $person  Who is signed in, as the API answers; null for the offline page,
     *                                 which asks the API nothing and so is given only the entries offered
     *                                 to everyone.
     * @return list<PortalMenuEntry>
     */
    public function entriesFor(?PortalPerson $person): array
    {
        return array_values(array_filter(
            $this->entries(),
            static fn (PortalMenuEntry $entry): bool => $person === null ? $entry->isForEveryone() : $entry->isOfferedTo($person),
        ));
    }

    /**
     * What the bar along the top shows the person, in order: each entry of the bar, and each group with
     * the entries it offers them at the group's own position. A group that offers none is left out, and
     * one that offers a single entry is that entry alone, with no heading.
     *
     * @param  ?PortalPerson  $person  Who is signed in; null for the offline page ({@see entriesFor()}).
     * @return list<PortalMenuEntry|PortalMenuGroup>
     */
    public function barFor(?PortalPerson $person): array
    {
        $bar = [];
        $grouped = [];
        foreach ($this->entriesFor($person) as $entry) {
            if ($entry->place === PortalMenuPlace::Bar) {
                $bar[] = ['position' => $entry->position, 'label' => $entry->label, 'item' => $entry];
            } elseif ($entry->place->isGroup()) {
                $grouped[$entry->place->value][] = $entry;
            }
        }
        foreach ($grouped as $place => $entries) {
            $group = PortalMenuPlace::from($place);
            $item = count($entries) === 1 ? $entries[0] : new PortalMenuGroup($group, $entries);
            $bar[] = ['position' => $group->position(), 'label' => $group->heading(), 'item' => $item];
        }
        usort($bar, static fn (array $first, array $second): int => [$first['position'], $first['label']] <=> [$second['position'], $second['label']]);

        return array_map(static fn (array $placed): PortalMenuEntry|PortalMenuGroup => $placed['item'], $bar);
    }

    /**
     * The entries of the account menu the person is offered, in order. The account menu itself ends with
     * the way to their sign-in and security and with signing out, which are not entries of this menu.
     *
     * @param  PortalPerson  $person  Who is signed in, as the API answers.
     * @return list<PortalMenuEntry>
     */
    public function accountFor(PortalPerson $person): array
    {
        return array_values(array_filter(
            $this->entriesFor($person),
            static fn (PortalMenuEntry $entry): bool => $entry->place === PortalMenuPlace::Account,
        ));
    }
}
