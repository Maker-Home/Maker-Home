{{--
    A tool's page or an area's (App\Http\Controllers\Admin\Places\ShowPlace, ACC-29, ACC-12, HW-5, D285):
    $place as the API reads it, and its status. A tool names its area. An area names the area it is inside,
    its address and, where $stewards is given (the person may see who holds roles), its stewards; then
    $inside, the areas directly inside it, and $areaTools, its own tools. The Hardware card lists each piece
    located there with its status and its demonstration, where the API gave the person the hardware
    ($place->hardware is null where it did not), and Add hardware here. A deleted one offers none of its
    actions. Each is drawn disabled, with the kit's sentence, where the person may not make the call it makes:
    Add hardware here, Edit, Take out of service, or Return to service for a mark of its own, and an area's
    Delete, which is also drawn disabled with $retireWords where they may not move what is inside it.
    $maySetRequirements says whether they may set its requirements, for the Requires card. $now is the
    moment each piece's last seen is counted from. A tool's Facts
    say In use or Free after its status and how its sessions run, each piece of the Hardware card says
    until when the session its key holds open runs, and under that card stands the Sessions card
    (admin.places.sessionsCard, from $sessions), ACC-9. The Requires card is
    admin.certifications.requiresCard's, and the Age rules card under it admin.places.ageRulesCard's. An
    area's Hours card, after it, is admin.places.hoursCard's; a tool's page has none. The age rules and the
    hours are groups of Edit, and their cards have no press of their own. An area's page loads
    formFits.js for the rows of its Edit requirements, which it opens in a modal.

    Its presses act in place. The page's parts are its head (#placeHead) and everything under it
    (#placeBody), which Edit's save, Take out of service's save and Return to service redraw
    (ShowPlace::WHOLE), a refusal of Return to service drawn at the top of the body. Return to service and
    the Requires card's Remove carry the place's version tag as it was read (App\Support\Admin\RecordTags),
    which every save of the place changes, so the saves of the Requires card redraw the head and the
    Requires card with their own (ShowPlace::REQUIRES). An area's Delete opens
    its dialog (admin.places.retire), which asks where what is inside moves, draws a refusal in itself, and
    once done redraws both parts, the area drawn deleted. Each comes back here
    (App\Http\Middleware\BackToPlaces). Add hardware here leads to a page that shows the new hardware's
    set-up once, so it is a page of its own.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\ApiClient\HardwareLocationType')
@use('App\Support\Admin\HardwareWords')
@use('App\Support\Admin\LocationChoice')
@use('App\Support\Admin\PlaceWords')
@use('App\Support\Admin\ToolSessionWords')
@php
    $routes = PlaceWords::routes($place->type);
    $tools = $place->type === HardwareLocationType::Tool;
@endphp
<x-layouts.admin :title="$place->name">
    @if (! $tools)
        <x-slot:scripts>
            <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        </x-slot:scripts>
    @endif
    <x-page-header :title="$place->name" id="placeHead" data-mh-part>
        {{ PlaceWords::noun($place->type) }}{{ $place->retired ? ', deleted' : '' }}.
        @if (! $place->retired)
            <x-slot:actions>
                @if ($tools)
                    <x-permitted-action operation="changeTool" label="Edit" testid="editPlace">
                        <a class="btn btn-outline-primary" href="{{ route('admin.tools.edit', ['placeId' => $place->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Places\ShowPlace::WHOLE }}" data-testid="editPlace">Edit</a>
                    </x-permitted-action>
                @else
                    <x-permitted-action operation="changeArea" label="Edit" testid="editPlace">
                        <a class="btn btn-outline-primary" href="{{ route('admin.areas.edit', ['placeId' => $place->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Places\ShowPlace::WHOLE }}" data-testid="editPlace">Edit</a>
                    </x-permitted-action>
                @endif
                @if ($place->markedHere())
                    @if ($tools)
                        <x-permitted-action operation="returnToolToService" label="Return to service" testid="returnToService">
                            <x-confirm-action id="returnToService" testid="returnToService" label="Return to service" :title="'Return '.$place->name.' to service?'" confirm="Return it" method="delete" tone="primary"
                                              :action="route('admin.tools.returnToService', ['placeId' => $place->id])" :target="\App\Http\Controllers\Admin\Places\ShowPlace::WHOLE"
                                              :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Places\PlaceAct::FORM, $place->etag)">
                                <p class="mb-0">Scans there are checked as usual again, unless an area it is inside is out of service.</p>
                            </x-confirm-action>
                        </x-permitted-action>
                    @else
                        <x-permitted-action operation="returnAreaToService" label="Return to service" testid="returnToService">
                            <x-confirm-action id="returnToService" testid="returnToService" label="Return to service" :title="'Return '.$place->name.' to service?'" confirm="Return it" method="delete" tone="primary"
                                              :action="route('admin.areas.returnToService', ['placeId' => $place->id])" :target="\App\Http\Controllers\Admin\Places\ShowPlace::WHOLE"
                                              :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Places\PlaceAct::FORM, $place->etag)">
                                <p class="mb-0">Scans there are checked as usual again, unless an area it is inside is out of service.</p>
                            </x-confirm-action>
                        </x-permitted-action>
                    @endif
                @elseif ($tools)
                    <x-permitted-action operation="takeToolOutOfService" label="Take out of service" testid="takeOutOfService">
                        <a class="btn btn-outline-danger" href="{{ route('admin.tools.outOfService', ['placeId' => $place->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Places\ShowPlace::WHOLE }}" data-testid="takeOutOfService">Take out of service</a>
                    </x-permitted-action>
                @else
                    <x-permitted-action operation="takeAreaOutOfService" label="Take out of service" testid="takeOutOfService">
                        <a class="btn btn-outline-danger" href="{{ route('admin.areas.outOfService', ['placeId' => $place->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Places\ShowPlace::WHOLE }}" data-testid="takeOutOfService">Take out of service</a>
                    </x-permitted-action>
                @endif
                @if (! $tools)
                    <x-permitted-action operation="retireArea" :when="$retireWords === null" label="Delete" testid="retirePlace" :words="$retireWords ?? \App\Support\Kit\NoPermission::WORDS">
                        <a class="btn btn-outline-danger" href="{{ route('admin.areas.retire.confirm', ['placeId' => $place->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Places\ShowPlace::WHOLE }}" data-testid="retirePlace">Delete</a>
                    </x-permitted-action>
                @endif
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    <div id="placeBody" data-mh-part>
        @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Places\PlaceAct::FORM])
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
                @if ($tools && $place->sessionMode !== null && $place->sessionSeconds !== null)
                    <dt class="col-5">Session</dt><dd class="col-7" data-testid="placeSession">{{ ToolSessionWords::setting($place->sessionMode, $place->sessionSeconds) }}</dd>
                @endif
            </dl>
        </x-card>
        @include('admin.certifications.requiresCard', ['place' => $place, 'mayManage' => $maySetRequirements])
        @include('admin.places.ageRulesCard', ['place' => $place])
        @if (! $tools)
            @include('admin.places.hoursCard', ['place' => $place])
        @endif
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
                                @php($session = HardwareWords::session($piece, $moments->zone()))
                                @if ($session !== null)
                                    <div data-testid="hardwareSession">{{ $session }}</div>
                                @endif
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
                    <x-permitted-action operation="addHardware" label="Add hardware here" testid="addHardwareHere">
                        <a class="btn btn-primary" href="{{ route('admin.hardware.new', ['location' => LocationChoice::value($place->type, $place->id)]) }}" data-mh-modal data-mh-page data-testid="addHardwareHere">Add hardware here</a>
                    </x-permitted-action>
                </div>
            @endif
        </x-card>
        @if ($tools)
            @include('admin.places.sessionsCard', ['place' => $place, 'sessions' => $sessions])
        @endif
    </div>
</x-layouts.admin>
