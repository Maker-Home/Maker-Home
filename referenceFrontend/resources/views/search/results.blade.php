{{--
    What a search found, as the results page draws it and as the search box's script moves it under the
    box (App\Http\Controllers\Search\ShowSearchResults): the element marked data-mh-search-results.

    A refusal comes first, in the server's words: "not set up" and "not working" (`unavailable`) as a
    plain notice, any other refusal as a refusal. Then each group of $found (App\ApiClient\SearchGroupLines)
    that has lines, in the server's fixed order, under its heading, with "See all" where the server offers
    a further page. Then, for the member's area, the line to the directory ($directory), and last "Go to",
    the area's own menu entries that the words match ($goTo, App\Support\Search\GoToLine), which needs
    nothing of the server's search. Where nothing at all was found the page says so. $area is the
    App\Enums\SearchArea, which makes each line's address; $words the App\Support\Search\TypedWords.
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
    @foreach ($found as $item)
        @php
            $group = $item->group instanceof \App\ApiClient\SearchGroup ? $item->group : null;
        @endphp
        @if ($group !== null && $item->lines->items !== [])
            <x-card :title="\App\Support\Search\SearchGroupWords::heading($group)" :id="'searchGroup-'.$group->value" flush testid="searchGroup"
                    :href="$item->lines->nextCursor !== null ? route($area->groupRoute(), ['searchGroupKey' => $group->value, \App\Support\Search\TypedWords::FIELD => $words->text]) : null">
                <div class="list-group list-group-flush">
                    @foreach ($item->lines->items as $line)
                        <x-search.line :line="$line" :group="$group" :area="$area" />
                    @endforeach
                </div>
            </x-card>
        @endif
    @endforeach
    @if ($directory !== null)
        <x-card title="Directory" id="searchGroup-directory" flush testid="searchDirectory">
            <div class="list-group list-group-flush">
                <a class="list-group-item list-group-item-action" href="{{ $directory }}">Look for “{{ $words->text }}” in the member directory</a>
            </div>
        </x-card>
    @endif
    @if ($goTo !== [])
        <x-card :title="\App\Support\Search\SearchGroupWords::GO_TO" id="searchGroup-goTo" flush testid="searchGoTo">
            <div class="list-group list-group-flush">
                @foreach ($goTo as $entry)
                    <a class="list-group-item list-group-item-action" href="{{ $entry->address }}" data-testid="goToLine">
                        <span class="fw-medium">{{ $entry->label }}</span>
                        @if ($entry->heading !== null)
                            <span class="small text-secondary">in {{ $entry->heading }}</span>
                        @endif
                    </a>
                @endforeach
            </div>
        </x-card>
    @endif
</div>
