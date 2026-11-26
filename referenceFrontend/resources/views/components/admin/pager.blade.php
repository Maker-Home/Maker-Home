{{--
    The pages of an admin list, by the API's cursor (docs/design.md API-5): back to the first page, and on
    to the next while the API gives a cursor for it. A cursor only goes forward, so there is no page before.
    The one pager of every admin list. It is given the addresses, `first` (null on the first page) and
    `next` (null on the last); or the API's `cursor` for the next page (null on the last) and the query field `name` that
    carries this list's cursor, so two lists on one page page apart, and it makes the addresses from the
    page's path, the list's own `filters` (the query fields it keeps from page to page) and the cursor,
    never from the whole of the request's address. Where a list names no filters, the page's other query
    fields are kept but any that a sign-in secret or a card's number could travel in (App\Support\SecretFields::KEPT_OUT). `footer`
    puts it in a card's footer. `list` is the client's list answer of the page drawn, asked with
    returnTotalSize: the pager says its total beside the links, as "142 total", and "10,000+ total" where the
    count stopped at its ceiling (docs/design.md ADM-1), the total alone on a list of one page. Nothing
    is said of an empty list, whose own empty state says so, nor where the answer carries no total; nothing
    at all is drawn for one page with no total. The total and the links stand in one row to the right,
    and where a phone's width does not hold both, the links wrap under the total, nothing hidden. `target` names the parts of the
    page a link redraws in place (public/assets/parts.js), the list's bar and its results, written on each
    link as data-mh-target, so a page is read and drawn without loading the page and the address follows;
    nothing more is drawn where none is given.
--}}
@props(['list' => null, 'first' => null, 'next' => null, 'cursor' => false, 'name' => 'cursor', 'label' => 'Pages of the list', 'footer' => false, 'filters' => null, 'target' => null])
@php
    if ($cursor !== false) {
        $query = request()->query();
        $kept = is_array($filters) ? array_intersect_key($query, array_flip($filters)) : array_diff_key($query, array_flip(\App\Support\SecretFields::KEPT_OUT));
        unset($kept[$name]);
        $at = static fn (array $fields): string => request()->url().($fields === [] ? '' : '?'.http_build_query($fields));
        $next = $cursor === null ? null : $at([...$kept, $name => $cursor]);
        $first = is_string(request()->query($name)) ? $at($kept) : null;
    }
    $total = $list === null ? null : \App\Support\Admin\Lists\ListTotal::words(count($list->items), $list->totalSize, $list->totalSizeIsMore);
    $links = $first !== null || $next !== null;
@endphp
@if ($links || $total !== null)
    @if ($footer)<div class="card-footer">@endif
    <div class="mh-pager d-flex flex-wrap justify-content-end align-items-center gap-2">
    @if ($total !== null)
    <span class="mh-pager__total text-secondary small" data-testid="listTotal">{{ $total }}</span>
    @endif
    @if ($links)
    <nav aria-label="{{ $label }}" data-testid="cursorPages">
        <ul class="pagination m-0 justify-content-end">
            @if ($first !== null)
                <li class="page-item"><a class="page-link" href="{{ $first }}"@if ($target !== null) data-mh-target="{{ $target }}"@endif>First page</a></li>
            @else
                <li class="page-item disabled"><span class="page-link">First page</span></li>
            @endif
            @if ($next !== null)
                <li class="page-item"><a class="page-link" href="{{ $next }}" rel="next" data-testid="nextPage"@if ($target !== null) data-mh-target="{{ $target }}"@endif>Next page</a></li>
            @else
                <li class="page-item disabled"><span class="page-link">Next page</span></li>
            @endif
        </ul>
    </nav>
    @endif
    </div>
    @if ($footer)</div>@endif
@endif
