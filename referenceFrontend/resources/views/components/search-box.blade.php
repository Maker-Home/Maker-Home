{{--
    The search box in the header of the admin's and the member's areas (docs/design.md D212), drawn after
    the brand and the menu, with the magnifier inside the field at its start. It is a plain form that
    sends the words typed, in the field `search`, to the area's results page (`action`), so with script
    off Enter opens that page. With script, assets/search.js fetches that same page from the frontend as
    a person types, after a pause and from two characters, and shows its results in a list that opens
    from the box's left edge, in the element marked data-mh-search-under; the focus stays in the box, the
    arrow keys move the choice through the lines, Enter opens the chosen one and Escape closes the list
    and empties the box. On a phone the box is not drawn: the header shows the magnifier
    (<x-search-link>), which opens the results page.
--}}
@props(['action'])
<form class="mh-search d-none d-md-block position-relative" role="search" aria-label="Search" method="get" action="{{ $action }}" data-mh-search data-testid="searchBox">
    <label class="visually-hidden" for="headerSearch">Search</label>
    <div class="input-icon">
        <span class="input-icon-addon"><x-icon name="search" /></span>
        <input class="form-control" type="search" id="headerSearch" name="{{ \App\Support\Search\TypedWords::FIELD }}" placeholder="Search" autocomplete="off" maxlength="100">
    </div>
    <div class="dropdown-menu show mh-search__under" id="headerSearchUnder" data-mh-search-under hidden></div>
</form>
