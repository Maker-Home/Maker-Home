{{--
    One line of a search (docs/design.md D212): the record's title and its detail as the server drew them
    from the record, with the words that matched marked (App\Support\Search\MarkedPieces, each piece
    escaped). `line` is an App\ApiClient\SearchResult, `group` its App\ApiClient\SearchGroup, and `area`
    the App\Enums\SearchArea, which names the record's own page in this area, or none where the frontend
    has none, so the line is drawn without a link. Where the group steps, `from` is the address of the
    group's page of lines and `at` the line's place among them, from 1, which the link carries so the
    record's page steps through the search (App\Support\Admin\Lists\Stepping); otherwise `from` is null.
    A line that is a link is marked data-mh-combobox-option, which the header box's list moves through,
    and any other data-mh-combobox-line. A past line (canceled, over, retired, voided, refunded, revoked
    or off) is greyed and says so in one word of its group's (App\Support\Search\SearchGroupWords::past()).
--}}
@props(['line', 'group', 'area', 'from' => null, 'at' => null])
@php
    $page = $area->lineRoute($group, $line->id);
    $steps = $from !== null && $at !== null ? [\App\Support\Admin\Lists\ListAddress::FIELD => $from, \App\Support\Admin\Lists\Stepping::AT => $at] : [];
    $href = $page === null ? null : route($page[0], $page[1] + $steps);
    $past = $line->past ? \App\Support\Search\SearchGroupWords::past($group) : null;
@endphp
@if ($href !== null)
    <a @class(['list-group-item', 'list-group-item-action', 'mh-search__line', 'text-secondary' => $past !== null]) href="{{ $href }}" data-mh-combobox-option data-testid="searchResult" @if ($past !== null) data-past @endif>
@else
    <div @class(['list-group-item', 'mh-search__line', 'text-secondary' => $past !== null]) data-mh-combobox-line data-testid="searchResult" @if ($past !== null) data-past @endif>
@endif
        <span class="mh-search__head">
            <span class="mh-search__title">{{ \App\Support\Search\MarkedPieces::html($line->title) }}</span>
            @if ($past !== null)
                <x-status tone="neutral" data-testid="searchLinePast">{{ $past }}</x-status>
            @endif
        </span>
        @if ($line->detail !== null)
            <span class="mh-search__detail">{{ \App\Support\Search\MarkedPieces::html($line->detail) }}</span>
        @endif
@if ($href !== null)
    </a>
@else
    </div>
@endif
