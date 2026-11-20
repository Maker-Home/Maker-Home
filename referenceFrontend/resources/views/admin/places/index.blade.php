{{--
    The Tools page and the Areas page (App\Http\Controllers\Admin\Places\ListPlaces, ACC-29, ACC-12, D284,
    D285): $type says which. For tools, $places is a page of the API's list, by name, $cursor the page's
    cursor and $nextCursor the next, and each row names its area and its status. For areas, $tree is every
    area drawn as its tree, each under the area it is inside, by name at each level, and each row names its
    address, its stewards where $stewards is given (the person may see who holds roles), and its status.
    A value taken from above has "From" and the area's name under it. Add, Edit and Delete are drawn
    disabled, with the kit's sentence, where $mayManage says the person lacks the permission to manage
    them, and Take out of service and Return to service, which is offered for a mark of the row's own, where
    $mayMark says they lack the permission to mark them. Deleted ones are listed as deleted and offer
    nothing. On a phone the table is a stack of blocks. The list is the part #placesList: Add's and Edit's
    saves, Take out of service's save, Return to service and Delete redraw it in place, a refusal of
    Return to service or Delete drawn at its top (App\Http\Middleware\BackToPlaces brings each back
    here). An area's Delete is drawn disabled with $retireWords, by the area's id, where the person may not
    move what is inside it. An area's Delete opens its dialog (admin.places.retire), which asks where what is inside moves
    and draws a refusal in itself.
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
        <x-slot:actions>
            <x-permitted-action :when="$mayManage" :label="'Add '.strtolower(PlaceWords::noun($type))" testid="addPlace">
                <a class="btn btn-primary" href="{{ route($routes.'new') }}" data-mh-modal data-mh-target="placesList" data-testid="addPlace">Add {{ strtolower(PlaceWords::noun($type)) }}</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    <x-card :title="$plural" id="placesTitle" part="placesList" flush testid="places">
        @if ($faults->refusalFor(\App\Http\Controllers\Admin\Places\PlaceAct::FORM) !== null)
            <div class="card-body pb-0" data-testid="placeActRefused"><x-refusal :refusal="$faults->refusalFor(\App\Http\Controllers\Admin\Places\PlaceAct::FORM)" /></div>
        @endif
        @if ($rows === [])
            <x-empty testid="noPlaces">No {{ strtolower($plural) }} yet. Add the first one, then locate a reader there.</x-empty>
        @else
            <x-table :label="$plural" :headings="$headings" actions>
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
                        <td>
                            @if (! $place->retired)
                                <div class="btn-list">
                                    <x-permitted-action :when="$mayManage" label="Edit" testid="editPlace" small>
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route($routes.'edit', ['placeId' => $place->id]) }}" data-mh-modal data-mh-target="placesList" data-testid="editPlace">Edit</a>
                                    </x-permitted-action>
                                    @if ($place->markedHere())
                                        <x-permitted-action :when="$mayMark" label="Return to service" testid="returnToService" small>
                                            <x-confirm-action :id="'return'.$loop->index" testid="returnToService" label="Return to service" :title="'Return '.$place->name.' to service?'" confirm="Return it" method="delete" tone="primary" small
                                                              :action="route($routes.'returnToService', ['placeId' => $place->id])" target="placesList">
                                                <p class="mb-0">Scans there are checked as usual again, unless an area it is inside is out of service.</p>
                                            </x-confirm-action>
                                        </x-permitted-action>
                                    @else
                                        <x-permitted-action :when="$mayMark" label="Take out of service" testid="takeOutOfService" small>
                                            <a class="btn btn-sm btn-outline-danger" href="{{ route($routes.'outOfService', ['placeId' => $place->id]) }}" data-mh-modal data-mh-target="placesList" data-testid="takeOutOfService">Take out of service</a>
                                        </x-permitted-action>
                                    @endif
                                    @php($lacking = $retireWords[$place->id] ?? null)
                                    <x-permitted-action :when="$mayManage && $lacking === null" label="Delete" testid="retirePlace" small :words="$mayManage && $lacking !== null ? $lacking : \App\Support\Kit\NoPermission::WORDS">
                                        @if ($tools)
                                            <x-confirm-action :id="'retire'.$loop->index" testid="retirePlace" label="Delete" :title="'Delete '.$place->name.'?'" confirm="Delete it" method="delete" small
                                                              :action="route($routes.'retire', ['placeId' => $place->id])" target="placesList">
                                                <p class="mb-0">It is kept in the history and can no longer be used. Move or delete its hardware first.</p>
                                            </x-confirm-action>
                                        @else
                                            <a class="btn btn-sm btn-outline-danger" href="{{ route('admin.areas.retire.confirm', ['placeId' => $place->id]) }}" data-mh-modal data-mh-target="placesList" data-testid="retirePlace">Delete</a>
                                        @endif
                                    </x-permitted-action>
                                </div>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        @if ($tools)
            <x-admin.pager target="placesList" footer :first="$cursor !== null ? route($routes.'index') : null" :next="$nextCursor !== null ? route($routes.'index', ['cursor' => $nextCursor]) : null" :label="'Pages of the '.strtolower($plural)" />
        @endif
    </x-card>
</x-layouts.admin>
