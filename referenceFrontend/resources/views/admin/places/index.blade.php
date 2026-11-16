{{--
    The Tools page and the Areas page (App\Http\Controllers\Admin\Places\ListPlaces, ACC-29, ACC-12, D284,
    D285): $type says which. For tools, $places is a page of the API's list, by name, $cursor the page's
    cursor and $nextCursor the next, and each row names its area and its status. For areas, $tree is every
    area drawn as its tree, each under the area it is inside, by name at each level, and each row names its
    address, its stewards where $stewards is given (the person may see who holds roles), and its status.
    A value taken from above has "From" and the area's name under it. $mayManage draws Add, Edit and
    Retire, and $mayMark Take out of service and Return to service, which is offered for a mark of the row's
    own. Retired ones are listed as retired and offer nothing. On a phone the table is a stack of blocks.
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
    <x-page-header :title="$plural">
        @if ($tools)
            A tool is a machine that access is controlled to, such as a laser cutter. Readers are located at tools.
        @else
            An area is a place that access is controlled to: a site, a building, a shop or a room. Each is drawn under the area it is inside.
        @endif
        @if ($mayManage)
            <x-slot:actions>
                <a class="btn btn-primary" href="{{ route($routes.'new') }}" data-mh-modal data-testid="addPlace">Add {{ strtolower(PlaceWords::noun($type)) }}</a>
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    <x-card :title="$plural" id="placesTitle" flush testid="places">
        @if ($rows === [])
            <x-empty testid="noPlaces">
                @if ($mayManage)
                    No {{ strtolower($plural) }} yet. Add the first one, then locate a reader there.
                @else
                    No {{ strtolower($plural) }} yet. An admin who keeps them adds them here.
                @endif
            </x-empty>
        @else
            <x-table :label="$plural" :headings="$headings" :actions="$mayManage || $mayMark">
                @foreach ($rows as ['area' => $place, 'depth' => $depth])
                    <tr data-testid="placeRow" data-depth="{{ $depth }}">
                        <td>
                            <span @class(['mh-inside-'.min($depth, 3) => $depth > 0])>
                                <a href="{{ route($routes.'show', ['placeId' => $place->id]) }}">{{ $place->name }}</a>
                            </span>
                        </td>
                        @if ($tools)
                            <td>{{ $place->area?->name ?? 'None' }}</td>
                        @else
                            <td data-testid="placeAddress">@include('admin.places.address', ['place' => $place])</td>
                            @if ($stewards !== null)
                                <td data-testid="placeStewards">@include('admin.places.stewards', ['stewards' => $stewards->of($place, $tree)])</td>
                            @endif
                        @endif
                        <td data-testid="placeStatus">@include('admin.places.status', ['place' => $place])</td>
                        @if ($mayManage || $mayMark)
                            <td>
                                @if (! $place->retired)
                                    <div class="btn-list">
                                        @if ($mayManage)
                                            <a class="btn btn-sm btn-outline-primary" href="{{ route($routes.'edit', ['placeId' => $place->id]) }}" data-mh-modal data-testid="editPlace">Edit</a>
                                        @endif
                                        @if ($mayMark)
                                            @if ($place->markedHere())
                                                <x-confirm-action :id="'return'.$loop->index" testid="returnToService" label="Return to service" :title="'Return '.$place->name.' to service?'" confirm="Return it" method="delete" tone="primary" small
                                                                  :action="route($routes.'returnToService', ['placeId' => $place->id])">
                                                    <p class="mb-0">Scans there are checked as usual again, unless an area it is inside is out of service.</p>
                                                </x-confirm-action>
                                            @else
                                                <a class="btn btn-sm btn-outline-danger" href="{{ route($routes.'outOfService', ['placeId' => $place->id]) }}" data-mh-modal data-testid="takeOutOfService">Take out of service</a>
                                            @endif
                                        @endif
                                        @if ($mayManage)
                                            <x-confirm-action :id="'retire'.$loop->index" testid="retirePlace" label="Retire" :title="'Retire '.$place->name.'?'" confirm="Retire it" method="delete" small
                                                              :action="route($routes.'retire', ['placeId' => $place->id])">
                                                <p class="mb-0">For {{ $tools ? 'a tool' : 'an area' }} that is gone. It stays on this list as retired. Move or retire {{ $tools ? 'its hardware' : 'the areas, tools and hardware in it' }} first.</p>
                                            </x-confirm-action>
                                        @endif
                                    </div>
                                @endif
                            </td>
                        @endif
                    </tr>
                @endforeach
            </x-table>
        @endif
        @if ($tools)
            <x-admin.pager footer :first="$cursor !== null ? route($routes.'index') : null" :next="$nextCursor !== null ? route($routes.'index', ['cursor' => $nextCursor]) : null" :label="'Pages of the '.strtolower($plural)" />
        @endif
    </x-card>
</x-layouts.admin>
