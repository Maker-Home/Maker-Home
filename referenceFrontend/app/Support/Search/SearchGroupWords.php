<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\ApiClient\SearchGroup;

/**
 * The words a person reads for each group of a search: its heading, the word a line of it carries when
 * the server marks it past, and the keys line under the header box's list. A line says only whether its record is past, so the word is the one
 * that fits every past record of the group: a session that is over or canceled is "Past", and the server
 * draws "Canceled" in the session's own detail.
 */
final class SearchGroupWords
{
    /** The heading of the group the frontend makes from its own menu. */
    public const string GO_TO = 'Go to';

    /** The line under the header box's list that says which keys move and open (<x-search-box>). */
    public const string KEYS = '↑ ↓ to move · Enter to open · Esc to close';

    /**
     * The group's heading.
     *
     * @param  SearchGroup  $group  The group.
     */
    public static function heading(SearchGroup $group): string
    {
        return match ($group) {
            SearchGroup::People => 'People',
            SearchGroup::Sessions => 'Sessions',
            SearchGroup::Programs => 'Programs',
            SearchGroup::Certifications => 'Certifications',
            SearchGroup::Invoices => 'Invoices',
            SearchGroup::Payments => 'Payments',
            SearchGroup::Documents => 'Documents',
            SearchGroup::Plans => 'Plans',
            SearchGroup::Roles => 'Roles',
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
            SearchGroup::Sessions, SearchGroup::People => 'Past',
            SearchGroup::Programs, SearchGroup::Certifications, SearchGroup::Documents, SearchGroup::Plans, SearchGroup::Roles => 'Deleted',
            SearchGroup::Invoices => 'Voided',
            SearchGroup::Payments => 'Refunded',
            SearchGroup::Clients => 'Removed',
            SearchGroup::Plugins => 'Off',
        };
    }
}
