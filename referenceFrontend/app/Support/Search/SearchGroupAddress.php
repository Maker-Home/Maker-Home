<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\ApiClient\SearchGroup;

/**
 * The part of the address of "See all" that names a group of a search: `/admin/search/<this>` and
 * `/portal/search/<this>`. It is the frontend's own, so a group the server renames keeps the address a
 * person may have kept: the server's documents are still the frontend's pages. Every other group is
 * named by its key.
 */
final class SearchGroupAddress
{
    /** The groups whose address is not their key, by the key. */
    private const array KEPT = [
        'documents' => 'pages',
    ];

    /**
     * The address part of a group.
     *
     * @param  SearchGroup  $group  The group.
     */
    public static function of(SearchGroup $group): string
    {
        return self::KEPT[$group->value] ?? $group->value;
    }

    /**
     * The group an address part names, or null for none.
     *
     * @param  string  $address  The part of the address.
     */
    public static function groupOf(string $address): ?SearchGroup
    {
        $key = array_search($address, self::KEPT, true);
        if (is_string($key)) {
            return SearchGroup::from($key);
        }

        return isset(self::KEPT[$address]) ? null : SearchGroup::tryFrom($address);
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
