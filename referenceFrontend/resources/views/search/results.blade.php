{{--
    What a search found, as the results page draws it and as the search box's script moves it under the
    box (App\Http\Controllers\Search\ShowSearchResults): the element marked data-mh-search-results.

    A refusal comes first, in the server's words: "not set up" and "not working" (`unavailable`) as a
    plain notice, any other refusal as a refusal. Then each group of $found (App\Support\Search\ResultsGroup),
    in the server's fixed order, under its heading, with a last line "See all" where the group has more
    than it draws. Then, for the member's area, the line to the directory ($directory), and last "Go to",
    the area's own menu entries that the words match ($goTo, App\Support\Search\GoToLine), each as
    "Section › Entry", which needs nothing of the server's search. Where nothing at all was found the page
    says so. $area is the App\Enums\SearchArea, which makes each line's address; $words the
    App\Support\Search\TypedWords.

    Each group is marked data-mh-search-group and each link that opens something data-mh-search-result,
    which the box's script reads to make the list under the box one a person moves through with the keys.
--}}
<div id="searchResults" class="d-flex flex-column gap-3" data-mh-search-results data-testid="searchResults">
    @if ($refusal !== null)
        @if ($unavailable)
            <div class="alert alert-warning mb-0" role="status" data-testid="searchUnavailable">{{ $refusal->message }}</div>
        @else
            <x-refusal :refusal="$refusal" />
        @endif
    @elseif ($words->tooShort())
        <p class="mb-0" data-testid="searchTooShort">Type at least two letters to search.</p>
    @endif
    @if ($words->askable() && $refusal === null && $found === [] && $goTo === [])
        <x-empty icon="search" testid="nothingFound">Nothing found for these words. Check the spelling, or try fewer words.</x-empty>
    @endif
    @foreach ($found as $shown)
        <x-card :title="\App\Support\Search\SearchGroupWords::heading($shown->group)" :id="'searchGroup-'.$shown->group->value" flush testid="searchGroup" data-mh-search-group>
            <div class="list-group list-group-flush">
                @foreach ($shown->lines as $line)
                    <x-search.line :line="$line" :group="$shown->group" :area="$area" />
                @endforeach
                @if ($shown->more)
                    <a class="list-group-item list-group-item-action mh-search__line mh-search__see-all" href="{{ route($area->groupRoute(), ['searchGroupKey' => $shown->group->value, \App\Support\Search\TypedWords::FIELD => $words->text]) }}" data-mh-search-result data-testid="searchSeeAll">
                        <span class="mh-search__title">{{ $shown->seeAll() }}</span>
                    </a>
                @endif
            </div>
        </x-card>
    @endforeach
    @if ($directory !== null)
        <x-card title="Directory" id="searchGroup-directory" flush testid="searchDirectory" data-mh-search-group>
            <div class="list-group list-group-flush">
                <a class="list-group-item list-group-item-action mh-search__line" href="{{ $directory }}" data-mh-search-result>
                    <span class="mh-search__title">Look for “{{ $words->text }}” in the member directory</span>
                </a>
            </div>
        </x-card>
    @endif
    @if ($goTo !== [])
        <x-card :title="\App\Support\Search\SearchGroupWords::GO_TO" id="searchGroup-goTo" flush testid="searchGoTo" data-mh-search-group>
            <div class="list-group list-group-flush">
                @foreach ($goTo as $entry)
                    <a class="list-group-item list-group-item-action mh-search__line" href="{{ $entry->address }}" data-mh-search-result data-testid="goToLine">
                        <span class="mh-search__title">{{ $entry->heading !== null ? $entry->heading.' › '.$entry->label : $entry->label }}</span>
                    </a>
                @endforeach
            </div>
        </x-card>
    @endif
</div>
