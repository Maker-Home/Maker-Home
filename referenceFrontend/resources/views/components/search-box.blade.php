{{--
    The search box in the header of the admin's and the member's areas (docs/design.md D212). It is a
    plain form that sends the words typed, in the field `search`, to the area's results page (`action`),
    so with script off Enter opens that page. With script, assets/search.js fetches that same page from
    the frontend as a person types, after a pause and from two characters, and moves its results under
    the box, into the element marked data-mh-search-under; the arrow keys move through the lines, Enter
    opens one and Escape closes them. On a phone the box is not drawn: the header shows a link to the
    results page, which holds the box at full width.
--}}
@props(['action'])
<form class="mh-search d-none d-md-block position-relative" role="search" aria-label="Search" method="get" action="{{ $action }}" data-mh-search data-testid="searchBox">
    <label class="visually-hidden" for="headerSearch">Search</label>
    <input class="form-control" type="search" id="headerSearch" name="{{ \App\Support\Search\TypedWords::FIELD }}" placeholder="Search" autocomplete="off" maxlength="100">
    <div class="dropdown-menu dropdown-menu-end show mh-search__under p-2" id="headerSearchUnder" data-mh-search-under hidden></div>
</form>
<a class="btn btn-ghost-secondary btn-icon d-md-none" href="{{ $action }}" aria-label="Search" data-testid="searchLink"><x-icon name="search" /></a>
