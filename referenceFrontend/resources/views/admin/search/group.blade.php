{{--
    The admin area's "See all", one group's lines of a search (App\Http\Controllers\Search\ShowSearchGroup,
    search.group), in the admin layout.
--}}
<x-layouts.admin :title="\App\Support\Search\SearchGroupWords::heading($group).' found'">
    @include('search.group')
</x-layouts.admin>
