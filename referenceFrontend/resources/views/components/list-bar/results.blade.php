{{--
    The results of the list under the list's bar (<x-list-bar>, docs/design.md ADM-1): everything the
    page draws for what the list holds, its refusal, its empty state, its rows and its pager, as one part
    of the page with the id `listResults` (App\Support\Admin\Lists\ListBar::RESULTS) and the mark
    data-mh-part. The bar's Apply, its views and Clear all, and the pager given the bar's target
    (App\Support\Admin\Lists\ListBar::TARGET), redraw it in place with the bar (public/assets/parts.js).
    It draws nothing of its own around the slot but the element that holds it.
--}}
<div id="{{ \App\Support\Admin\Lists\ListBar::RESULTS }}" data-mh-part data-testid="listResults">
    {{ $slot }}
</div>
