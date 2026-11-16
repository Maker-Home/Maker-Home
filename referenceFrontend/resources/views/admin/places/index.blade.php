{{--
    The Tools page and the Areas page (App\Http\Controllers\Admin\Places\ListPlaces, ACC-29, ACC-12): $type
    says which, and $places is a page of the API's list, by name, $cursor the page's cursor and $nextCursor
    the next. Each row names its shop, a tool its area and an area whether it is an outside door, and its
    status: In service, or Out of service with its reason and since when. $mayManage draws Add, Edit and
    Retire, and $mayMark Take out of service and Return to service. Retired ones are listed as retired and
    offer nothing. On a phone the table is a stack of blocks.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\ApiClient\HardwareLocationType')
@use('App\Support\Admin\PlaceWords')
@php
    $routes = PlaceWords::routes($type);
    $tools = $type === HardwareLocationType::Tool;
    $plural = PlaceWords::plural($type);
@endphp
<x-layouts.admin :title="$plural">
    <x-page-header :title="$plural">
        @if ($tools)
            A tool is a machine that access is controlled to, such as a laser cutter. Readers are located at tools.
        @else
            An area is a room, a door or a zone that access is controlled to. Mark the doors to outside, so a scan there puts a person in the building.
        @endif
        @if ($mayManage)
            <x-slot:actions>
                <a class="btn btn-primary" href="{{ route($routes.'new') }}" data-mh-modal data-testid="addPlace">Add {{ strtolower(PlaceWords::noun($type)) }}</a>
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    <x-card :title="$plural" id="placesTitle" flush testid="places">
        @if ($places === [])
            <x-empty testid="noPlaces">
                @if ($mayManage)
                    No {{ strtolower($plural) }} yet. Add the first one, then locate a reader there.
                @else
                    No {{ strtolower($plural) }} yet. An admin who keeps them adds them here.
                @endif
            </x-empty>
        @else
            <x-table :label="$plural" :headings="['Name', 'Shop', $tools ? 'Area' : 'Outside door', 'Status']" :actions="$mayManage || $mayMark">
                @foreach ($places as $place)
                    <tr data-testid="placeRow">
                        <td><a href="{{ route($routes.'show', ['placeId' => $place->id]) }}">{{ $place->name }}</a></td>
                        <td>{{ $place->shop?->name ?? 'None' }}</td>
                        <td>{{ $tools ? ($place->area?->name ?? 'None') : ($place->outsideDoor ? 'Yes' : 'No') }}</td>
                        <td data-testid="placeStatus">
                            @if ($place->retired)
                                Retired
                            @elseif ($place->inService)
                                In service
                            @else
                                <span class="badge bg-danger-lt">Out of service</span> {{ $place->outOfServiceReason }}
                                @if ($place->outOfServiceSince !== null)
                                    <div class="form-hint">Since {{ $moments->show($place->outOfServiceSince) }}.</div>
                                @endif
                            @endif
                        </td>
                        @if ($mayManage || $mayMark)
                            <td>
                                @if (! $place->retired)
                                    <div class="btn-list">
                                        @if ($mayManage)
                                            <a class="btn btn-sm btn-outline-primary" href="{{ route($routes.'edit', ['placeId' => $place->id]) }}" data-mh-modal data-testid="editPlace">Edit</a>
                                        @endif
                                        @if ($mayMark)
                                            @if ($place->inService)
                                                <a class="btn btn-sm btn-outline-danger" href="{{ route($routes.'outOfService', ['placeId' => $place->id]) }}" data-mh-modal data-testid="takeOutOfService">Take out of service</a>
                                            @else
                                                <x-confirm-action :id="'return'.$loop->index" testid="returnToService" label="Return to service" :title="'Return '.$place->name.' to service?'" confirm="Return it" method="delete" tone="primary" small
                                                                  :action="route($routes.'returnToService', ['placeId' => $place->id])">
                                                    <p class="mb-0">Scans there are checked as usual again.</p>
                                                </x-confirm-action>
                                            @endif
                                        @endif
                                        @if ($mayManage)
                                            <x-confirm-action :id="'retire'.$loop->index" testid="retirePlace" label="Retire" :title="'Retire '.$place->name.'?'" confirm="Retire it" method="delete" small
                                                              :action="route($routes.'retire', ['placeId' => $place->id])">
                                                <p class="mb-0">For {{ $tools ? 'a tool' : 'an area' }} that is gone. It stays on this list as retired. Move or retire its hardware first.</p>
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
        <x-admin.pager footer :first="$cursor !== null ? route($routes.'index') : null" :next="$nextCursor !== null ? route($routes.'index', ['cursor' => $nextCursor]) : null" :label="'Pages of the '.strtolower($plural)" />
    </x-card>
</x-layouts.admin>
