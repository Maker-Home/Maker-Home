{{--
    The body of "See all" in either area (ADM-13): one group's ($group) lines ($lines) of a search for
    $words, best first, a page at a time, with the pager ($first, $previous, $next) and the total the server
    counted beside it ($total, the words). A refusal is drawn in the server's words, "not set up" and "not
    working" ($unavailable) as a plain notice. Where the group steps, $stepFrom is this page's own address,
    which each line's link carries with the line's place among the group's lines ($linesBefore and its
    place on this page); otherwise null.
--}}
@php
    $heading = \App\Support\Search\SearchGroupWords::heading($group);
@endphp
<x-page-header :title="$heading" :back="route($area->resultsRoute(), [\App\Support\Search\TypedWords::FIELD => $words->text])" back-label="All results">
    Found for “{{ $words->text }}”, best first.
</x-page-header>
@if ($refusal !== null)
    @if ($unavailable)
        <x-alert tone="warning" data-testid="searchUnavailable">{{ $refusal->message }}</x-alert>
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
                    <x-feature::search.line :line="$line" :group="$group" :area="$area" :from="$stepFrom" :at="$linesBefore + $loop->iteration" />
                @endforeach
            </div>
        @endif
        <x-pager :first="$first" :previous="$previous" :next="$next" :total="$lines === [] ? null : $total" target="searchGroupLines" label="Pages of the lines found" footer />
    </section>
@endif
