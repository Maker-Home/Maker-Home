{{--
    A tool's page or an area's (App\Http\Controllers\Admin\Places\ShowPlace, ACC-29, ACC-12, HW-5, D285):
    $place as the API reads it, and its status. A tool names its area. An area names the area it is inside,
    its address and, where $stewards is given (the person may see who holds roles), its stewards; then
    $inside, the areas directly inside it, and $areaTools, its own tools. The Hardware card lists each piece
    located there with its status and its demonstration, where the API gave the person the hardware
    ($place->hardware is null where it did not), and Add hardware here. A deleted one offers none of its
    actions. Each is drawn disabled, with the kit's sentence, where the person lacks its permission: Add
    hardware here where $mayAddHardware says they may not add hardware, Edit where $mayManage says they may
    not manage it, and Take out of service, or Return to service for a mark of its own, where $mayMark says
    they may not mark it. $now is the moment each piece's last seen is counted from. The Requires card is
    admin.certifications.requiresCard's.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\ApiClient\HardwareLocationType')
@use('App\Support\Admin\HardwareWords')
@use('App\Support\Admin\LocationChoice')
@use('App\Support\Admin\PlaceWords')
@php
    $routes = PlaceWords::routes($place->type);
    $tools = $place->type === HardwareLocationType::Tool;
@endphp
<x-layouts.admin :title="$place->name">
    <x-page-header :title="$place->name">
        {{ PlaceWords::noun($place->type) }}{{ $place->retired ? ', deleted' : '' }}.
        @if (! $place->retired)
            <x-slot:actions>
                <x-permitted-action :when="$mayManage" label="Edit" testid="editPlace">
                    <a class="btn btn-outline-primary" href="{{ route($routes.'edit', ['placeId' => $place->id]) }}" data-mh-modal data-testid="editPlace">Edit</a>
                </x-permitted-action>
                @if ($place->markedHere())
                    <x-permitted-action :when="$mayMark" label="Return to service" testid="returnToService">
                        <x-confirm-action id="returnToService" testid="returnToService" label="Return to service" :title="'Return '.$place->name.' to service?'" confirm="Return it" method="delete" tone="primary"
                                          :action="route($routes.'returnToService', ['placeId' => $place->id])">
                            <p class="mb-0">Scans there are checked as usual again, unless an area it is inside is out of service.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                @else
                    <x-permitted-action :when="$mayMark" label="Take out of service" testid="takeOutOfService">
                        <a class="btn btn-outline-danger" href="{{ route($routes.'outOfService', ['placeId' => $place->id]) }}" data-mh-modal data-testid="takeOutOfService">Take out of service</a>
                    </x-permitted-action>
                @endif
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    <x-card title="Facts" id="placeFacts" testid="placeFacts">
        <dl class="row mb-0">
            @if ($tools)
                <dt class="col-5">Area</dt><dd class="col-7">{{ $place->area?->name ?? 'None' }}</dd>
            @else
                <dt class="col-5">Inside</dt>
                <dd class="col-7" data-testid="placeInside">
                    @if ($place->area === null)
                        Nothing: a building or a site
                    @elseif ($tree?->find($place->area->id) !== null)
                        <a href="{{ route($routes.'show', ['placeId' => $place->area->id]) }}">{{ $place->area->name }}</a>
                    @else
                        {{ $place->area->name }}
                    @endif
                </dd>
                <dt class="col-5">Address</dt><dd class="col-7" data-testid="placeAddress">@include('admin.places.address', ['place' => $place])</dd>
                @if ($stewards !== null)
                    <dt class="col-5">Stewards</dt><dd class="col-7" data-testid="placeStewards">@include('admin.places.stewards', ['stewards' => $stewards])</dd>
                @endif
            @endif
            <dt class="col-5">Status</dt>
            <dd class="col-7" data-testid="placeStatus">@include('admin.places.status', ['place' => $place, 'long' => true])</dd>
        </dl>
    </x-card>
    @include('admin.certifications.requiresCard', ['place' => $place, 'mayManage' => $mayManage])
    @if (! $tools)
        <x-card title="Areas inside" id="placeInsideAreas" flush testid="placeInsideAreas">
            @if ($inside === [])
                <x-empty testid="noAreasInside">No area is inside this one.</x-empty>
            @else
                <x-table label="Areas inside" :headings="['Name', 'Status']">
                    @foreach ($inside as $one)
                        <tr data-testid="areaInside">
                            <td><a href="{{ route($routes.'show', ['placeId' => $one->id]) }}">{{ $one->name }}</a></td>
                            <td>@include('admin.places.status', ['place' => $one])</td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
        </x-card>
        <x-card title="Tools" id="placeTools" flush testid="placeTools">
            @if ($areaTools === [])
                <x-empty testid="noToolsHere">No tool is in this area.</x-empty>
            @else
                <x-table label="Tools" :headings="['Name', 'Status']">
                    @foreach ($areaTools as $tool)
                        <tr data-testid="toolHere">
                            <td><a href="{{ route('admin.tools.show', ['placeId' => $tool->id]) }}">{{ $tool->name }}</a></td>
                            <td>@include('admin.places.status', ['place' => $tool])</td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
        </x-card>
    @endif
    <x-card title="Hardware" id="placeHardware" flush testid="placeHardware">
        @if ($place->hardware === null)
            <x-empty testid="hardwareNotShown">You may not see the hardware here.</x-empty>
        @elseif ($place->hardware === [])
            <x-empty testid="noHardwareHere">No hardware is located here yet.</x-empty>
        @else
            <x-table label="Hardware here" :headings="['Name', 'Type', 'Status', 'Demonstration']">
                @foreach ($place->hardware as $piece)
                    @php($lastSeen = HardwareWords::lastSeen($piece, $now))
                    <tr data-testid="hardwareHere">
                        <td>{{ $piece->name }}</td>
                        <td>{{ HardwareWords::type($piece->type) }}</td>
                        <td>
                            {{ HardwareWords::status($piece) }}
                            @if ($lastSeen !== null)
                                <div class="form-hint">{{ $lastSeen }}</div>
                            @endif
                        </td>
                        <td>{{ $piece->demonstration === null ? 'None' : 'In a demonstration until '.$moments->show($piece->demonstration->endsAt) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        @if (! $place->retired)
            <div class="card-footer">
                <x-permitted-action :when="$mayAddHardware" label="Add hardware here" testid="addHardwareHere">
                    <a class="btn btn-primary" href="{{ route('admin.hardware.new', ['location' => LocationChoice::value($place->type, $place->id)]) }}" data-mh-modal data-testid="addHardwareHere">Add hardware here</a>
                </x-permitted-action>
            </div>
        @endif
    </x-card>
</x-layouts.admin>
