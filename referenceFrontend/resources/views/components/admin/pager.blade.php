{{--
    The pages of an admin list, by the API's cursor (docs/design.md API-5): back to the first page, and on
    to the next while the API gives a cursor for it. A cursor only goes forward, so there is no page before.
    The one pager of every admin list. It is given the addresses, `first` (null on the first page) and
    `next` (null on the last); or the API's `cursor` for the next page (null on the last) and the query field `name` that
    carries this list's cursor, so two lists on one page page apart, and it makes the addresses from the
    page's path, the list's own `filters` (the query fields it keeps from page to page) and the cursor,
    never from the whole of the request's address. Where a list names no filters, the page's other query
    fields are kept but any that a sign-in secret could travel in (App\Support\SecretFields). `footer`
    puts it in a card's footer. Nothing is drawn for a list of one page.
--}}
@props(['first' => null, 'next' => null, 'cursor' => false, 'name' => 'cursor', 'label' => 'Pages of the list', 'footer' => false, 'filters' => null])
@php
    if ($cursor !== false) {
        $query = request()->query();
        $kept = is_array($filters) ? array_intersect_key($query, array_flip($filters)) : array_diff_key($query, array_flip(\App\Support\SecretFields::NAMES));
        unset($kept[$name]);
        $at = static fn (array $fields): string => request()->url().($fields === [] ? '' : '?'.http_build_query($fields));
        $next = $cursor === null ? null : $at([...$kept, $name => $cursor]);
        $first = is_string(request()->query($name)) ? $at($kept) : null;
    }
@endphp
@if ($first !== null || $next !== null)
    @if ($footer)<div class="card-footer">@endif
    <nav aria-label="{{ $label }}" data-testid="cursorPages">
        <ul class="pagination m-0 justify-content-end">
            @if ($first !== null)
                <li class="page-item"><a class="page-link" href="{{ $first }}">First page</a></li>
            @else
                <li class="page-item disabled"><span class="page-link">First page</span></li>
            @endif
            @if ($next !== null)
                <li class="page-item"><a class="page-link" href="{{ $next }}" rel="next" data-testid="nextPage">Next page</a></li>
            @else
                <li class="page-item disabled"><span class="page-link">Next page</span></li>
            @endif
        </ul>
    </nav>
    @if ($footer)</div>@endif
@endif
