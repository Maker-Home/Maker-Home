<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\SearchGroup;

/**
 * The registry of what can be searched (docs/design.md ADM-13, INT-1): each part that offers a type adds
 * its source here once, from its own service provider's `boot()`, under the group the source answers. A
 * source is made the first time it is asked for, so a part's services are not built at boot. `mh stubs
 * waiting` names each group no part has added a source for; a registry with one source still lacks the
 * others.
 */
final class SearchSources
{
    /** @var array<string, \Closure(): SearchSource> What makes each source, by its group's value. */
    private array $makers = [];

    /** @var array<string, SearchSource> Each source made, by its group's value. */
    private array $made = [];

    /**
     * Add the source of one group.
     *
     * @param  SearchGroup  $group  The group it answers.
     * @param  \Closure(): SearchSource  $make  Makes the source, once.
     *
     * @throws \LogicException When the group has a source already.
     */
    public function add(SearchGroup $group, \Closure $make): void
    {
        if (isset($this->makers[$group->value])) {
            throw new \LogicException("The search group {$group->value} has a source already.");
        }
        $this->makers[$group->value] = $make;
    }

    /**
     * Whether a part has added the source of a group.
     *
     * @param  SearchGroup  $group  The group.
     */
    public function has(SearchGroup $group): bool
    {
        return isset($this->makers[$group->value]);
    }

    /**
     * The groups that have a source, in the fixed order of the groups.
     *
     * @return list<SearchGroup>
     */
    public function groups(): array
    {
        return array_values(array_filter(SearchGroup::cases(), $this->has(...)));
    }

    /**
     * The source of a group; null while no part has added it.
     *
     * @param  SearchGroup  $group  The group.
     *
     * @throws \LogicException When the source made answers another group than the one it was added under.
     */
    public function source(SearchGroup $group): ?SearchSource
    {
        if (isset($this->made[$group->value])) {
            return $this->made[$group->value];
        }
        $make = $this->makers[$group->value] ?? null;
        if ($make === null) {
            return null;
        }
        $source = $make();
        if ($source->group() !== $group) {
            throw new \LogicException('The source added under the search group '.$group->value.' answers '.$source->group()->value.'.');
        }

        return $this->made[$group->value] = $source;
    }

    /**
     * Every source, in the fixed order of the groups.
     *
     * @return list<SearchSource>
     */
    public function all(): array
    {
        $sources = [];
        foreach ($this->groups() as $group) {
            $source = $this->source($group);
            if ($source !== null) {
                $sources[] = $source;
            }
        }

        return $sources;
    }

    /**
     * The sources that watch a type of record, in the fixed order of the groups.
     *
     * @param  string  $type  The type, as the audit trail names it.
     * @return list<SearchSource>
     */
    public function watching(string $type): array
    {
        return array_values(array_filter($this->all(), static fn (SearchSource $source): bool => in_array($type, $source->watches(), true)));
    }
}
