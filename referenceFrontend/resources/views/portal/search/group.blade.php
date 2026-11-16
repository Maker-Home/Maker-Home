{{--
    The member's area's "See all", one group's lines of a search (App\Http\Controllers\Search\ShowSearchGroup,
    search.group), in the member's layout.
--}}
<x-layouts.portal :title="\App\Support\Search\SearchGroupWords::heading($group).' found'">
    @include('search.group')
</x-layouts.portal>
