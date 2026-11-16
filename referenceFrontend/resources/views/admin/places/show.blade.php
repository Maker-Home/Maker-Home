{{--
    A tool's page or an area's (App\Http\Controllers\Admin\Places\ShowPlace, ACC-29, ACC-12, HW-5): $place
    as the API reads it, with its shop, a tool its area and an area whether it is an outside door, and its
    status. The Hardware card lists each piece located there with its status and its demonstration, where
    the API gave the person the hardware ($place->hardware is null where it did not), and Add hardware
    here where $mayAddHardware says the person may add hardware. $mayManage draws Edit, and $mayMark Take
    out of service or Return to service. $now is the moment each piece's last seen is counted from.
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
        {{ PlaceWords::noun($place->type) }}{{ $place->retired ? ', retired' : '' }}.
        @if (! $place->retired && ($mayManage || $mayMark))
            <x-slot:actions>
                @if ($mayManage)
                    <a class="btn btn-outline-primary" href="{{ route($routes.'edit', ['placeId' => $place->id]) }}" data-mh-modal data-testid="editPlace">Edit</a>
                @endif
                @if ($mayMark)
                    @if ($place->inService)
                        <a class="btn btn-outline-danger" href="{{ route($routes.'outOfService', ['placeId' => $place->id]) }}" data-mh-modal data-testid="takeOutOfService">Take out of service</a>
                    @else
                        <x-confirm-action id="returnToService" testid="returnToService" label="Return to service" :title="'Return '.$place->name.' to service?'" confirm="Return it" method="delete" tone="primary"
                                          :action="route($routes.'returnToService', ['placeId' => $place->id])">
                            <p class="mb-0">Scans there are checked as usual again.</p>
                        </x-confirm-action>
                    @endif
                @endif
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    <x-card title="Facts" id="placeFacts" testid="placeFacts">
        <dl class="row mb-0">
            <dt class="col-5">Shop</dt><dd class="col-7">{{ $place->shop?->name ?? 'None' }}</dd>
            @if ($tools)
                <dt class="col-5">Area</dt><dd class="col-7">{{ $place->area?->name ?? 'None' }}</dd>
            @else
                <dt class="col-5">Outside door</dt><dd class="col-7">{{ $place->outsideDoor ? 'Yes' : 'No' }}</dd>
            @endif
            <dt class="col-5">Status</dt>
            <dd class="col-7" data-testid="placeStatus">
                {{ $place->inService ? 'In service' : 'Out of service' }}
                @if (! $place->inService)
                    <div>{{ $place->outOfServiceReason }}</div>
                    @if ($place->outOfServiceSince !== null)
                        <div class="form-hint">Since {{ $moments->show($place->outOfServiceSince) }}. Every scan here is refused until it is returned to service.</div>
                    @endif
                @endif
            </dd>
        </dl>
    </x-card>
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
        @if ($mayAddHardware && ! $place->retired)
            <div class="card-footer">
                <a class="btn btn-primary" href="{{ route('admin.hardware.new', ['location' => LocationChoice::value($place->type, $place->id)]) }}" data-mh-modal data-testid="addHardwareHere">Add hardware here</a>
            </div>
        @endif
    </x-card>
</x-layouts.admin>
