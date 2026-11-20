{{--
    The body of "See all" in either area (App\Http\Controllers\Search\ShowSearchGroup): one group's lines
    of a search, best first, a page at a time, with Previous and Next where there is such a page. It shows
    no total, since the server answers none for search. A refusal is drawn in the server's words, "not set
    up" and "not working" as a plain notice. $group is the App\ApiClient\SearchGroup, $lines its
    App\ApiClient\SearchResult of this page, $area the App\Enums\SearchArea, $words the words typed, and
    $previous and $next the addresses of the pages beside, or null. Where the group steps, $stepFrom is
    this page's own address, which each line's link carries with the line's place among the group's
    lines, $linesBefore and its place on this page; otherwise null. The lines are a part,
    #searchGroupLines, which Previous and Next redraw in place.
--}}
@php
    $heading = \App\Support\Search\SearchGroupWords::heading($group);
@endphp
<x-page-header :title="$heading" :back="route($area->resultsRoute(), [\App\Support\Search\TypedWords::FIELD => $words->text])" back-label="All results">
    Found for “{{ $words->text }}”, best first.
</x-page-header>
@if ($refusal !== null)
    @if ($unavailable)
        <div class="alert alert-warning" role="status" data-testid="searchUnavailable">{{ $refusal->message }}</div>
    @else
        <x-refusal :refusal="$refusal" />
    @endif
@else
    <section id="searchGroupLines" data-mh-part class="card" aria-labelledby="searchGroupTitle" data-testid="searchGroup">
        <div class="card-header"><h2 class="card-title" id="searchGroupTitle">{{ $heading }}</h2></div>
        @if ($lines === [])
            <div class="card-body">
                <x-empty icon="search" testid="nothingFound">No results for these words. Check the spelling, or try fewer words.</x-empty>
            </div>
        @else
            <div class="list-group list-group-flush">
                @foreach ($lines as $line)
                    <x-search.line :line="$line" :group="$group" :area="$area" :from="$stepFrom" :at="$linesBefore + $loop->iteration" />
                @endforeach
            </div>
        @endif
        @if ($previous !== null || $next !== null)
            <div class="card-footer">
                <nav aria-label="Pages of the lines found" data-testid="searchPages">
                    <ul class="pagination m-0 justify-content-end">
                        @if ($previous !== null)
                            <li class="page-item"><a class="page-link" href="{{ $previous }}" rel="prev" data-mh-target="searchGroupLines" data-testid="previousPage">Previous</a></li>
                        @else
                            <li class="page-item disabled"><span class="page-link">Previous</span></li>
                        @endif
                        @if ($next !== null)
                            <li class="page-item"><a class="page-link" href="{{ $next }}" rel="next" data-mh-target="searchGroupLines" data-testid="nextPage">Next</a></li>
                        @else
                            <li class="page-item disabled"><span class="page-link">Next</span></li>
                        @endif
                    </ul>
                </nav>
            </div>
        @endif
    </section>
@endif
