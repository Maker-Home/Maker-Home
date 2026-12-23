{{--
    Where a component stands in the app, under its entry: the pages that use it, as their menu entries name
    them (`pages`, up to five), and "and others" past them (`more`). Nothing is drawn for one that no page uses.
    Classes: .mh-kit-where, .mh-kit-where__label.
--}}
@props(['pages' => [], 'more' => false])
@if ($pages !== [])
    @php
        $named = match (true) {
            $more => implode(', ', $pages).' and others',
            count($pages) === 1 => $pages[0],
            default => implode(', ', array_slice($pages, 0, -1)).' and '.$pages[count($pages) - 1],
        };
    @endphp
    <p class="mh-kit-where" data-testid="kitWhere"><span class="mh-kit-where__label">Where it stands:</span> {{ $named }}.</p>
@endif
