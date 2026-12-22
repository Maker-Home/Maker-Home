{{--
    The search bar that stands in the header for the search box where the box has no room, below 77.5rem
    (docs/design.md ADM-13, D212), in the admin's and the member's areas alike. It is a <details> element:
    its <summary> is the magnifier, drawn before the account menu, and pressing it opens a bar the full
    width of the window directly under the header, holding the same combobox as the box (<x-search-box>),
    whose list opens under its field. It opens and closes with script off, and Enter in its field opens the
    area's results page (`action`). With script, public/assets/menu.js puts the focus in the field as it
    opens and closes it on Escape, on a press outside it and when another list opens, and "/" opens it
    (public/assets/search.js). From 77.5rem the box is drawn and this is not.
--}}
@use('App\Support\Search\SearchGroupWords')
@props(['action'])
<details class="mh-search-bar" data-testid="searchBar">
    <summary class="btn btn-outline-primary btn-icon" aria-label="Search" data-testid="searchButton"><x-icon name="search" /></summary>
    <div class="mh-search mh-search-bar__panel">
        <x-combobox :source="$action" label="Search" hide-label placeholder="Search" id="barSearch" float opens :keys="SearchGroupWords::KEYS" data-mh-search />
    </div>
</details>
