{{--
    The body of the results page in either area (App\Http\Controllers\Search\ShowSearchResults): the
    title, the box at full width with the words typed, which works with script off, and what was found
    (search.results). The area's own view puts it in the area's layout.
--}}
<x-page-header title="Search" />
<form class="mb-4" role="search" aria-label="Search again" method="get" action="{{ route($area->resultsRoute()) }}" data-testid="searchPageBox">
    <label class="form-label" for="searchWords">Words to find</label>
    <div class="input-group">
        <input class="form-control" type="search" id="searchWords" name="{{ \App\Support\Search\TypedWords::FIELD }}" value="{{ $words->text }}" maxlength="100" autocomplete="off">
        <button class="btn btn-primary" type="submit">Search</button>
    </div>
</form>
@include('search.results')
