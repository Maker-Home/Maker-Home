<?php

declare(strict_types=1);

namespace App\Http\Resources\Search;

use App\Enums\Catalogue\SearchGroup;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Search\SearchGroupCount;
use App\Support\Search\SearchStateView;

/**
 * How search stands, as the API gives it (ADM-13, ADM-15). It holds nothing of the copy
 * itself (ADM-14).
 */
#[Example(['setUp' => true, 'working' => true, 'rebuilding' => false])]
final readonly class SearchState
{
    /**
     * @param  bool  $setUp  Whether this server has a search engine set up: its host and key are in the server's environment.
     * @param  bool  $working  Whether the engine answers and takes the key now. False where search is not set up.
     * @param  bool  $rebuilding  Whether a run is bringing the copy in step with the records now: a rebuild, or the hourly catch-up.
     * @param  list<SearchGroupState>  $groups  Each group that can be searched, in the fixed order of the groups.
     */
    public function __construct(
        public bool $setUp,
        #[Derived] public bool $working,
        #[Derived] public bool $rebuilding,
        #[Derived] #[AtMost(SearchGroup::class)] public array $groups,
    ) {}

    /**
     * The answer for the state now.
     *
     * @param  SearchStateView  $state  The state.
     */
    public static function of(SearchStateView $state): self
    {
        return new self($state->setUp, $state->working, $state->rebuilding, array_map(static fn (SearchGroupCount $count): SearchGroupState => SearchGroupState::of($count), $state->groups));
    }
}
