<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\ApiClient\SearchGroup;
use App\ApiClient\SearchGroupResults;
use App\ApiClient\SearchResult;

/**
 * One group as the results page draws it, and so as it shows under the search box (docs/design.md
 * D212): its lines with the past ones after the others, each part in the server's order, cut to the
 * group's own limit, and whether there is more of it than is drawn, which "See all" then leads to. The
 * people found are the line most often wanted, so their group draws the most lines; events and invoices
 * draw fewer, and every other group fewer again. The server is asked for {@see ASKED} lines of each
 * group, the most any group draws, so a further page or a line cut off is the one sign of more, and no
 * count is shown (ADM-14).
 */
final readonly class ResultsGroup
{
    /** How many lines of each group the results page asks the server for. */
    public const int ASKED = 8;

    /**
     * @param  SearchGroup  $group  The group.
     * @param  list<SearchResult>  $lines  The lines drawn, past ones last, never more than the group's limit.
     * @param  bool  $more  Whether the group has lines beyond those drawn.
     */
    public function __construct(
        public SearchGroup $group,
        public array $lines,
        public bool $more,
    ) {}

    /**
     * The group to draw from what the server answered, or null where the group is one this frontend
     * does not know or the server gave it no lines.
     *
     * @param  SearchGroupResults  $found  A group of the server's answer.
     */
    public static function from(SearchGroupResults $found): ?self
    {
        if (! $found->group instanceof SearchGroup || $found->results->items === []) {
            return null;
        }
        $lines = [
            ...array_filter($found->results->items, static fn (SearchResult $line): bool => ! $line->past),
            ...array_filter($found->results->items, static fn (SearchResult $line): bool => $line->past),
        ];
        $limit = self::limitOf($found->group);

        return new self($found->group, array_slice($lines, 0, $limit), $found->results->nextCursor !== null || count($lines) > $limit);
    }

    /**
     * The most lines a group draws on the results page.
     *
     * @param  SearchGroup  $group  The group.
     */
    public static function limitOf(SearchGroup $group): int
    {
        return match ($group) {
            SearchGroup::People => 8,
            SearchGroup::Events, SearchGroup::Invoices => 5,
            SearchGroup::Courses, SearchGroup::Payments, SearchGroup::Pages, SearchGroup::Plans, SearchGroup::Rooms,
            SearchGroup::Roles, SearchGroup::IntegrationKeys, SearchGroup::Clients, SearchGroup::Plugins => 3,
        };
    }

    /**
     * The words of the line that leads to the rest of the group, as "See all people". A heading that begins with an
     * abbreviation keeps its capitals, as "See all API keys".
     */
    public function seeAll(): string
    {
        $heading = SearchGroupWords::heading($this->group);

        return 'See all '.(preg_match('/^\p{Lu}{2}/u', $heading) === 1 ? $heading : mb_strtolower($heading, 'UTF-8'));
    }
}
