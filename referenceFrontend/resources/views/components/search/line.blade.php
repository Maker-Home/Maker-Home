{{--
    One line of a search (docs/design.md D212): the record's title and its detail as the server drew them
    from the record, with the words that matched marked (App\Support\Search\MarkedPieces, each piece
    escaped). `line` is an App\ApiClient\SearchLine, `group` its App\ApiClient\SearchGroup, and `area`
    the App\Enums\SearchArea, which names the record's own page in this area, or none where the frontend
    has none, so the line is drawn without a link. A past line (canceled, over, retired, voided, refunded, revoked or off) is greyed and says so in
    one word of its group's (App\Support\Search\SearchGroupWords::past()).
--}}
@props(['line', 'group', 'area'])
@php
    $page = $area->lineRoute($group, $line->id);
    $href = $page === null ? null : route($page[0], $page[1]);
    $past = $line->past ? \App\Support\Search\SearchGroupWords::past($group) : null;
@endphp
@if ($href !== null)
    <a @class(['list-group-item', 'list-group-item-action', 'text-secondary' => $past !== null]) href="{{ $href }}" data-testid="searchLine" @if ($past !== null) data-past @endif>
@else
    <div @class(['list-group-item', 'text-secondary' => $past !== null]) data-testid="searchLine" @if ($past !== null) data-past @endif>
@endif
        <div class="d-flex align-items-baseline gap-2">
            <span class="fw-medium">{{ \App\Support\Search\MarkedPieces::html($line->title) }}</span>
            @if ($past !== null)
                <span class="badge bg-secondary-lt" data-testid="searchLinePast">{{ $past }}</span>
            @endif
        </div>
        @if ($line->detail !== null)
            <div class="small text-secondary">{{ \App\Support\Search\MarkedPieces::html($line->detail) }}</div>
        @endif
@if ($href !== null)
    </a>
@else
    </div>
@endif
