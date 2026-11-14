<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\Enums\PortalMenuPlace;

/**
 * A group of the member's menu bar as it is drawn for one person: its place, which gives its heading and
 * where it stands, and the entries in it the person is offered, in order, two or more of them
 * ({@see PortalMenu::barFor()}).
 */
final readonly class PortalMenuGroup
{
    /**
     * @param  PortalMenuPlace  $place  The group.
     * @param  list<PortalMenuEntry>  $entries  Its entries the person is offered, in the order it shows them.
     */
    public function __construct(
        public PortalMenuPlace $place,
        public array $entries,
    ) {}

    /**
     * The group's heading.
     */
    public function heading(): string
    {
        return $this->place->heading();
    }

    /**
     * The route names the group holds the page of, as Laravel's `routeIs()` takes them.
     *
     * @return list<string>
     */
    public function marksRoutes(): array
    {
        return array_merge(...array_map(static fn (PortalMenuEntry $entry): array => $entry->marksRoutes(), $this->entries));
    }
}
