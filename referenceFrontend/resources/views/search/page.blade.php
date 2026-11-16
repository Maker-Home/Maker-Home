{{--
    The body of the results page in either area (App\Http\Controllers\Search\ShowSearchResults): the
    title, the box at full width with the words typed, which works with script off, and what was found
    (search.results). The area's own view puts it in the area's layout.

    The form is marked data-mh-search-page: as a person types in it, assets/search.js asks for this page
    again and draws its results in place, at every width, so on a phone, where the header has no box, the
    results still follow the typing. With no words typed yet, the field takes the focus as the page opens.
--}}
<x-page-header title="Search" />
<form class="mb-4" role="search" aria-label="Search again" method="get" action="{{ route($area->resultsRoute()) }}" data-mh-search-page data-testid="searchPageBox">
    <label class="visually-hidden" for="searchWords">Search</label>
    <div class="input-group">
        <input class="form-control" type="search" id="searchWords" name="{{ \App\Support\Search\TypedWords::FIELD }}" value="{{ $words->text }}" maxlength="100" autocomplete="off" @if ($words->none()) autofocus @endif>
        <button class="btn btn-primary" type="submit">Search</button>
    </div>
</form>
@include('search.results')
