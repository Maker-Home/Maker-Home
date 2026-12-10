{{--
    What a search found, as the results page draws it and as the header's box (<x-search-box>, the kit's
    combobox) shows it in its list (App\Http\Controllers\Search\ShowSearchResults): the element marked
    data-mh-combobox-rows.

    A refusal comes first, in the server's words: "not set up" and "not working" (`unavailable`) as a
    plain notice, any other refusal as a refusal. Then each group of $found (App\Support\Search\ResultsGroup),
    in the server's fixed order, under its heading, with a last line "See all" where the group has more
    than it draws. Then, last, "Go to", the area's own menu entries that the words match ($goTo, App\Support\Search\GoToLine), each as
    "Section › Entry", which needs nothing of the server's search. Where nothing at all was found the page
    says so. $area is the App\Enums\SearchArea, which makes each line's address; $words the
    App\Support\Search\TypedWords. Where a group steps, each of its lines' links carries the group's page
    of lines, with the words and no cursor, and the line's place under its heading.

    Each group is marked data-mh-combobox-group and each link that opens something data-mh-combobox-option,
    which public/assets/combobox.js reads to make the list under the box one a person moves through with
    the keys; what stands beside the groups, as a refusal, it shows above the list.
    The element is a part of the results page (#searchResults), which Search on that page redraws in place.
--}}
<div id="searchResults" class="d-flex flex-column gap-3" data-mh-part data-mh-combobox-rows="" data-testid="searchResults">
    @if ($refusal !== null)
        @if ($unavailable)
            <x-alert tone="warning" class="mb-0" data-testid="searchUnavailable">{{ $refusal->message }}</x-alert>
        @else
            <x-refusal :refusal="$refusal" />
        @endif
    @elseif ($words->tooShort())
        <p class="mb-0" data-testid="searchTooShort">Type at least two letters to search.</p>
    @endif
    @if ($words->askable() && $refusal === null && $found === [] && $goTo === [])
        <x-empty icon="search" testid="nothingFound">No results for these words. Check the spelling, or try fewer words.</x-empty>
    @endif
    @foreach ($found as $shown)
        @php
            $stepFrom = $area->steps($shown->group) ? route($area->groupRoute(), ['searchGroupKey' => \App\Support\Search\SearchGroupAddress::of($shown->group), \App\Support\Search\TypedWords::FIELD => $words->text], false) : null;
        @endphp
        <x-card :title="\App\Support\Search\SearchGroupWords::heading($shown->group)" :id="'searchGroup-'.$shown->group->value" flush testid="searchGroup" data-mh-combobox-group>
            <div class="list-group list-group-flush">
                @foreach ($shown->lines as $line)
                    <x-feature::search.line :line="$line" :group="$shown->group" :area="$area" :from="$stepFrom" :at="$loop->iteration" />
                @endforeach
                @if ($shown->more)
                    <a class="list-group-item list-group-item-action mh-search__line mh-search__see-all" href="{{ route($area->groupRoute(), ['searchGroupKey' => \App\Support\Search\SearchGroupAddress::of($shown->group), \App\Support\Search\TypedWords::FIELD => $words->text]) }}" data-mh-combobox-option data-testid="searchSeeAll">
                        <span class="mh-search__title">{{ $shown->seeAll() }}</span>
                    </a>
                @endif
            </div>
        </x-card>
    @endforeach
    @if ($goTo !== [])
        <x-card :title="\App\Support\Search\SearchGroupWords::GO_TO" id="searchGroup-goTo" flush testid="searchGoTo" data-mh-combobox-group>
            <div class="list-group list-group-flush">
                @foreach ($goTo as $entry)
                    <a class="list-group-item list-group-item-action mh-search__line" href="{{ $entry->address }}" data-mh-combobox-option data-testid="goToLine">
                        <span class="mh-search__title">{{ $entry->heading !== null ? $entry->heading.' › '.$entry->label : $entry->label }}</span>
                    </a>
                @endforeach
            </div>
        </x-card>
    @endif
</div>
