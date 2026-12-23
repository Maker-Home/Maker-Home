{{--
    What a search for $words found in an area ($area), as the results page draws it and as the header's
    box shows it in its list (ADM-13): a refusal first, in the server's words, "not set up" and "not
    working" ($unavailable) as a plain notice; then each group of $found under its heading, with "See all"
    where the group has more than it draws; then "Go to", the area's own menu entries that the words match
    ($goTo), which needs nothing of the server's search. Where nothing at all was found the page says so.
    Where a group steps, each of its lines' links carries the group's page of lines and the line's place
    under its heading.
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
            $stepFrom = $area->steps($shown->group) ? route($area->groupRoute(), ['searchGroupKey' => \App\Support\Search\SearchGroupPath::of($shown->group), \App\Support\Search\TypedWords::FIELD => $words->text], false) : null;
        @endphp
        <x-card :title="\App\Support\Search\SearchGroupWords::heading($shown->group)" :id="'searchGroup-'.$shown->group->value" flush testid="searchGroup" data-mh-combobox-group>
            <div class="list-group list-group-flush">
                @foreach ($shown->lines as $line)
                    <x-feature::search.line :line="$line" :group="$shown->group" :area="$area" :from="$stepFrom" :at="$loop->iteration" />
                @endforeach
                @if ($shown->more)
                    <a class="list-group-item list-group-item-action mh-search__line mh-search__see-all" href="{{ route($area->groupRoute(), ['searchGroupKey' => \App\Support\Search\SearchGroupPath::of($shown->group), \App\Support\Search\TypedWords::FIELD => $words->text]) }}" data-mh-combobox-option data-testid="searchSeeAll">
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
                    <a class="list-group-item list-group-item-action mh-search__line" href="{{ $entry->url }}" data-mh-combobox-option data-testid="goToLine">
                        <span class="mh-search__title">{{ $entry->heading !== null ? $entry->heading.' › '.$entry->label : $entry->label }}</span>
                    </a>
                @endforeach
            </div>
        </x-card>
    @endif
</div>
