<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\ApiClient\SearchGroup;

/**
 * The words a person reads for each group of a search: its heading, and the word a line of it carries
 * when the server marks it past. A line says only whether its record is past, so the word is the one
 * that fits every past record of the group: an event that is over or canceled is "Past", and the server
 * draws "Canceled" in the event's own detail.
 */
final class SearchGroupWords
{
    /** The heading of the group the frontend makes from its own menu. */
    public const string GO_TO = 'Go to';

    /**
     * The group's heading.
     *
     * @param  SearchGroup  $group  The group.
     */
    public static function heading(SearchGroup $group): string
    {
        return match ($group) {
            SearchGroup::People => 'People',
            SearchGroup::Events => 'Events',
            SearchGroup::Courses => 'Courses',
            SearchGroup::Invoices => 'Invoices',
            SearchGroup::Payments => 'Payments',
            SearchGroup::Pages => 'Pages',
            SearchGroup::Plans => 'Plans',
            SearchGroup::Rooms => 'Rooms',
            SearchGroup::Roles => 'Roles',
            SearchGroup::IntegrationKeys => 'Integration keys',
            SearchGroup::Clients => 'Apps',
            SearchGroup::Plugins => 'Plugins',
        };
    }

    /**
     * The word a past line of the group carries beside it, greyed.
     *
     * @param  SearchGroup  $group  The group.
     */
    public static function past(SearchGroup $group): string
    {
        return match ($group) {
            SearchGroup::Events, SearchGroup::People => 'Past',
            SearchGroup::Courses, SearchGroup::Pages, SearchGroup::Plans, SearchGroup::Rooms, SearchGroup::Roles => 'Retired',
            SearchGroup::Invoices => 'Voided',
            SearchGroup::Payments => 'Refunded',
            SearchGroup::IntegrationKeys => 'Revoked',
            SearchGroup::Clients => 'Removed',
            SearchGroup::Plugins => 'Off',
        };
    }
}
