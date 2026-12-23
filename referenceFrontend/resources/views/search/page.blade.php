{{--
    The body of the results page in either area (ADM-13): the title, the box at full width with the words
    typed ($words), which works with script off, and what was found. As a person types, the box asks for
    this page again by POST and draws its results in place, so on a phone, where the header has no box,
    the results still follow the typing. The area's own view puts it in the area's layout.
--}}
<x-page-header title="Search" />
<x-combobox :source="route($area->resultsRoute())" label="Search" hide-label :words="$words->text" live="searchResults" :autofocus="$words->none()" id="searchWords" data-mh-search-page data-mh-target="searchResults" data-testid="searchPageBox" />
@include('search.results')
