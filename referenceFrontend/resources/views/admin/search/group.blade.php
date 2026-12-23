{{--
    The admin area's "See all", one group's lines of a search, in the admin layout (ADM-13).
--}}
<x-layouts.admin :title="\App\Support\Search\SearchGroupWords::heading($group).' found'">
    @include('search.group')
</x-layouts.admin>
