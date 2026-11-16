{{--
    The magnifier that stands in the header for the search box on a phone, where the box has no room
    (docs/design.md D212): a link to the area's results page (`action`), drawn before the account menu.
    From the middle width up the box itself is drawn (<x-search-box>) and this is not.
--}}
@props(['action'])
<a class="btn btn-ghost-secondary btn-icon d-md-none" href="{{ $action }}" aria-label="Search" data-testid="searchLink"><x-icon name="search" /></a>
