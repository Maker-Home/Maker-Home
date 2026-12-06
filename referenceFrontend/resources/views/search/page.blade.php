{{--
    The body of the results page in either area (App\Http\Controllers\Search\ShowSearchResults): the
    title, the box at full width with the words typed, which works with script off, and what was found
    (search.results). The area's own view puts it in the area's layout.

    The form is marked data-mh-search-page: as a person types in it, assets/search.js asks for this page
    again and draws its results in place, at every width, so on a phone, where the header has no box, the
    results still follow the typing. Search pressed, the words empty or not, draws the results again in
    place too (data-mh-target, public/assets/parts.js), and the address is the page's for the words. With
    no words typed yet, the field takes the focus as the page opens.
--}}
<x-page-header title="Search" />
<form class="mb-2" role="search" aria-label="Search again" method="get" action="{{ route($area->resultsRoute()) }}" data-mh-search-page data-mh-target="searchResults" data-testid="searchPageBox">
    <x-field :field="\App\Support\Search\TypedWords::FIELD" id="searchWords" label="Search" type="search" :value="$words->text" maxlength="100" autocomplete="off" :autofocus="$words->none()" hide-label>
        <x-slot:suffix><x-button variant="primary">Search</x-button></x-slot:suffix>
    </x-field>
</form>
@include('search.results')
