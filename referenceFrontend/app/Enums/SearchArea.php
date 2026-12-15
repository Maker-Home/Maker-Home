<?php

declare(strict_types=1);

namespace App\Enums;

use App\ApiClient\SearchGroup;

/**
 * The two areas whose header holds the search box (docs/design.md D212): the admin's, which asks the
 * server for every group and lets the server leave out the groups the person may not search, and the
 * member's, which asks for the member's groups alone, programs and documents (ADM-13). Each area has its own results
 * page and its own page of one group, drawn in its own layout, and each line leads to the page of that
 * record in the same area.
 */
enum SearchArea: string
{
    case Admin = 'admin';
    case Member = 'member';

    /** The groups the member's area asks for, in their fixed order. */
    private const array MEMBER_GROUPS = [SearchGroup::Programs, SearchGroup::Documents];

    /**
     * The groups to ask the server for, by their keys with a comma between, as `listSearchGroups` takes
     * them; null for every group.
     */
    public function groupsAsked(): ?string
    {
        return match ($this) {
            self::Admin => null,
            self::Member => implode(',', array_map(static fn (SearchGroup $group): string => $group->value, self::MEMBER_GROUPS)),
        };
    }

    /**
     * Whether this area offers a group at all: the member's area offers its own groups alone.
     *
     * @param  SearchGroup  $group  The group.
     */
    public function offers(SearchGroup $group): bool
    {
        return $this === self::Admin || in_array($group, self::MEMBER_GROUPS, true);
    }

    /**
     * Whether a record's page opened from a line of this group steps through the group's lines
     * (docs/design.md ADM-1): in the admin's area, the people and the sessions, whose pages already step
     * through their lists; the member's area steps through nothing.
     *
     * @param  SearchGroup  $group  The line's group.
     */
    public function steps(SearchGroup $group): bool
    {
        return $this === self::Admin && in_array($group, [SearchGroup::People, SearchGroup::Sessions], true);
    }

    /**
     * The name of the route of this area's results page.
     */
    public function resultsRoute(): string
    {
        return match ($this) {
            self::Admin => 'admin.search',
            self::Member => 'portal.search',
        };
    }

    /**
     * The name of the route of this area's page of one group.
     */
    public function groupRoute(): string
    {
        return $this->resultsRoute().'.group';
    }

    /**
     * The view of this area's results page.
     *
     * @return view-string
     */
    public function resultsView(): string
    {
        return match ($this) {
            self::Admin => 'admin.search.index',
            self::Member => 'portal.search.index',
        };
    }

    /**
     * The view of this area's page of one group.
     *
     * @return view-string
     */
    public function groupView(): string
    {
        return match ($this) {
            self::Admin => 'admin.search.group',
            self::Member => 'portal.search.group',
        };
    }

    /**
     * The route of the page in this area that shows one record of a group, with its parameters, or null
     * where the frontend has none, so the line is drawn without a link.
     *
     * @param  SearchGroup  $group  The line's group.
     * @param  string  $id  The record's id, as its own operation takes it.
     * @return array{0: string, 1: array<string, string>}|null The route's name and its parameters.
     */
    public function lineRoute(SearchGroup $group, string $id): ?array
    {
        if ($this === self::Member) {
            return $group === SearchGroup::Programs ? ['portal.classes.program', ['programId' => $id]] : null;
        }

        return match ($group) {
            SearchGroup::People => ['admin.people.show', ['personId' => $id]],
            SearchGroup::Sessions => ['admin.sessions.show', ['sessionId' => $id]],
            SearchGroup::Programs => ['admin.programs.show', ['programId' => $id]],
            SearchGroup::Certifications => ['admin.certifications.show', ['certificationId' => $id]],
            SearchGroup::Plans => ['admin.plans.show', ['planId' => $id]],
            SearchGroup::Roles => ['admin.roles.show', ['roleId' => $id]],
            SearchGroup::Clients => ['admin.clients.show', ['clientId' => $id]],
            SearchGroup::Plugins => ['admin.plugins.show', ['pluginId' => $id]],
            SearchGroup::Invoices, SearchGroup::Payments, SearchGroup::Documents => null,
        };
    }
}
