{{--
    The Tools page and the Areas page (App\Http\Controllers\Admin\Places\ListPlaces, ACC-29, ACC-12, D284,
    D285): $type says which. For tools, $places is a page of the API's list, by name, $cursor the page's
    cursor, $nextCursor the next, $previousCursor the one before and $toolPage the API's answer, whose total the pager says, and each row names its area and its status. Over the tools stands the
    list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\Places\ToolList): Views, with the saved views of the list's report; then
    one form with Area and In service, sent by its one Apply; then Clear all. $kept is the address's
    filters, for the pager. A refusal of a saved view's form is shown above the bar. The list's results hold the part #placesList. For areas, $tree is every
    area drawn as its tree, each under the area it is inside, by name at each level, and each row names its
    address, its stewards where $stewards is given (the person may see who holds roles), and its status.
    A value taken from above has "From" and the area's name under it. Each row's name leads to its page,
    carrying the list's address ($from), so the page steps through the list. New tool and New area lead to
    the new one's page. New, Delete, Stop access here and Allow access again, which is offered for a mark
    of the row's own, are each drawn disabled,
    with the kit's sentence, where the person may not make the call it makes. Deleted ones are listed as deleted and offer
    nothing. On a phone the table is a stack of blocks. The list is the part #placesList: Take out of
    the stop's save, Allow access again and Delete redraw it in place, a refusal of
    Allow access again or Delete drawn at its top (App\Http\Middleware\BackToPlaces brings each back
    here). An area's Delete is drawn disabled with $retireWords, by the area's id, where the person may not
    move what is inside it. An area's Delete opens its dialog (admin.places.retire), which asks where what
    is inside moves and draws a refusal in itself.
--}}
@use('App\ApiClient\HardwareLocationType')
@use('App\Support\Admin\PlaceWords')
@php
    $routes = PlaceWords::routes($type);
    $tools = $type === HardwareLocationType::Tool;
    $plural = PlaceWords::plural($type);
    $rows = $tools ? array_map(static fn ($place): array => ['area' => $place, 'depth' => 0], $places) : $tree->rows;
    $headings = $tools ? ['Name', 'Area', 'Status'] : ($stewards !== null ? ['Name', 'Address', 'Stewards', 'Status'] : ['Name', 'Address', 'Status']);
@endphp
<x-layouts.admin :title="$plural">
    @if ($tools)
        <x-slot:scripts>
            <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
        </x-slot:scripts>
    @endif
    <x-page-header :title="$plural">
        @if ($tools)
            A tool is a machine that access is controlled to, such as a laser cutter. Readers are located at tools.
        @else
            An area is a place that access is controlled to: a site, a building, a shop or a room. Each is drawn under the area it is inside.
        @endif
        <x-slot:actions>
            @if ($tools)
                <x-button variant="primary" :href="route('admin.tools.new')" testid="addPlace" operation="createTool">New tool</x-button>
            @else
                <x-button variant="primary" :href="route('admin.areas.new')" testid="addPlace" operation="createArea">New area</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>
    @if ($bar !== null)
        @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])
        <x-list-bar :bar="$bar" :label="$plural" class="mb-3" />
    @endif
    @if ($tools)
        <x-list-bar.results>
            @include('admin.places.list')
        </x-list-bar.results>
    @else
        @include('admin.places.list')
    @endif
</x-layouts.admin>
