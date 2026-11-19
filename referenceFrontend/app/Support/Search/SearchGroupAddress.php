<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\ApiClient\SearchGroup;

/**
 * The part of the address of "See all" that names a group of a search: `/admin/search/<this>` and
 * `/portal/search/<this>`, the group's key. An address a group had before is answered by a permanent
 * redirect to its new one (App\Http\Controllers\MovedAddress): `/admin/search/pages` and
 * `/portal/search/pages` lead to the documents.
 */
final class SearchGroupAddress
{
    /**
     * The address part of a group.
     *
     * @param  SearchGroup  $group  The group.
     */
    public static function of(SearchGroup $group): string
    {
        return $group->value;
    }

    /**
     * The group an address part names, or null for none.
     *
     * @param  string  $address  The part of the address.
     */
    public static function groupOf(string $address): ?SearchGroup
    {
        return SearchGroup::tryFrom($address);
    }

    /**
     * The address part of every group.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return array_map(self::of(...), SearchGroup::cases());
    }
}
