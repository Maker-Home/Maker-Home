{{--
    The body of the results page in either area (App\Http\Controllers\Search\ShowSearchResults): the
    title, the box at full width with the words typed, which works with script off, and what was found
    (search.results). The area's own view puts it in the area's layout.

    The box is the kit's combobox in its live mode (<x-combobox live>), marked data-mh-search-page: as a
    person types in it, public/assets/combobox.js asks for this page again by POST and draws its results
    in place, at every width, so on a phone, where the header has no box, the results still follow the
    typing, and the address becomes the page's for the words once drawn. Search pressed, the words empty
    or not, draws the results again in place too (data-mh-target, public/assets/parts.js). With no words
    typed yet, the box takes the focus as the page opens.
--}}
<x-page-header title="Search" />
<x-combobox :source="route($area->resultsRoute())" label="Search" hide-label :words="$words->text" live="searchResults" :autofocus="$words->none()" id="searchWords" data-mh-search-page data-mh-target="searchResults" data-testid="searchPageBox" />
@include('search.results')
