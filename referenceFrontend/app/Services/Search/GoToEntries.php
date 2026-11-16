<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\ApiClient\PermissionKey;
use App\Enums\SearchArea;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use App\Support\Search\GoToLine;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * The group "Go to" of a search (docs/design.md D212): the entries of the area's own menu that the
 * person is offered, as the menu itself decides it, whose words match the words typed. It asks the
 * server nothing of its own, beyond what the area's menu already reads for its frame, so it works when
 * the server's search does not.
 */
final readonly class GoToEntries
{
    /** The most lines the group shows. */
    public const int MOST = 5;

    /**
     * @param  AdminMenu  $adminMenu  The admin area's menu.
     * @param  PortalMenu  $portalMenu  The member's area's menu.
     * @param  CurrentPerson  $caller  What the person may do, for the admin menu.
     * @param  PortalPerson  $member  The person, for the member's menu.
     * @param  UrlGenerator  $urls  Each entry's address.
     */
    public function __construct(
        private AdminMenu $adminMenu,
        private PortalMenu $portalMenu,
        private CurrentPerson $caller,
        private PortalPerson $member,
        private UrlGenerator $urls,
    ) {}

    /**
     * The lines for words typed in an area, in the menu's own order.
     *
     * @param  SearchArea  $area  The area searched in.
     * @param  string  $words  The words typed.
     * @return list<GoToLine> At most {@see MOST}.
     */
    public function for(SearchArea $area, string $words): array
    {
        $lines = match ($area) {
            SearchArea::Admin => array_map(
                fn (AdminMenuEntry $entry): GoToLine => new GoToLine($entry->label, $this->urls->route($entry->routeName), $entry->shownIn()->label()),
                $this->adminMenu->entriesFor(fn (PermissionKey $permission): bool => $this->caller->holds($permission)),
            ),
            SearchArea::Member => array_map(
                fn (PortalMenuEntry $entry): GoToLine => new GoToLine($entry->label, $this->urls->route($entry->routeName), $entry->place->isGroup() ? $entry->place->heading() : null),
                $this->portalMenu->entriesFor($this->member),
            ),
        };
        $matched = array_values(array_filter($lines, static fn (GoToLine $line): bool => GoToLine::matches($words, $line->label)));

        return array_slice($matched, 0, self::MOST);
    }
}
