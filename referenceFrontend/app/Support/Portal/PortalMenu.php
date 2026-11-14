<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\Services\Portal\PortalPerson;

/**
 * The portal's menu, fed by service providers: each portal package adds its own entries in its own
 * service provider, at the position the build gives it, and nobody edits the layout or a list
 * (docs/design.md section 12).
 *
 *     $this->callAfterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
 *         $menu->add(new PortalMenuEntry('Profile', 'portal.profile', 10));
 *     });
 *
 * One instance lives for the application; the portal layout reads {@see entriesFor()}, which leaves out
 * an entry whose page is not for the person. Two entries may not open the same route.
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
     * The entries in the order the menu shows them.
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
     * The entries the signed-in person is offered, in the order the menu shows them.
     *
     * @param  PortalPerson  $person  Who is signed in, as the API answers.
     * @return list<PortalMenuEntry>
     */
    public function entriesFor(PortalPerson $person): array
    {
        return array_values(array_filter(
            $this->entries(),
            static fn (PortalMenuEntry $entry): bool => $entry->isOfferedTo($person),
        ));
    }
}
