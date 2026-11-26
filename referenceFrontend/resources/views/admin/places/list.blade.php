{{--
    The card of the tools or the areas on their page (admin.places.index), the part #placesList: its rows
    and, for tools, its pager. It is given what the page is given. Each row's box that asks first carries
    the row's version tag as the list read it (App\Support\Admin\RecordTags), so a press after a refusal
    acts on the row as the list now draws it.
--}}
@use('App\Support\Admin\PlaceWords')
@php
    // The routes' start is read here too, so the walk over forms that send a record's tag can name this card's routes.
    $routes = PlaceWords::routes($type);
@endphp
<x-card :title="$plural" id="placesTitle" part="placesList" flush testid="places">
    @if ($faults->refusalFor(\App\Http\Controllers\Admin\Places\PlaceAct::FORM) !== null)
        <div class="card-body pb-0" data-testid="placeActRefused"><x-refusal :refusal="$faults->refusalFor(\App\Http\Controllers\Admin\Places\PlaceAct::FORM)" /></div>
    @endif
    @if ($rows === [] && $kept !== [])
        <x-empty testid="noPlacesMatch">
            No results.
            <x-slot:action><a class="btn btn-outline-secondary" href="{{ route($routes.'index') }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">Show every {{ strtolower(PlaceWords::noun($type)) }}</a></x-slot:action>
        </x-empty>
    @elseif ($rows === [])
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
                                @if ($tools)
                                    <x-permitted-action operation="changeTool" label="Edit" testid="editPlace" small>
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.tools.edit', ['placeId' => $place->id]) }}" data-mh-modal data-mh-target="placesList" data-testid="editPlace">Edit</a>
                                    </x-permitted-action>
                                @else
                                    <x-permitted-action operation="changeArea" label="Edit" testid="editPlace" small>
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.areas.edit', ['placeId' => $place->id]) }}" data-mh-modal data-mh-target="placesList" data-testid="editPlace">Edit</a>
                                    </x-permitted-action>
                                @endif
                                @if ($place->markedHere() && $tools)
                                    <x-permitted-action operation="returnToolToService" label="Return to service" testid="returnToService" small>
                                        <x-confirm-action :id="'return'.$loop->index" testid="returnToService" label="Return to service" :title="'Return '.$place->name.' to service?'" confirm="Return it" method="delete" tone="primary" small
                                                          :action="route('admin.tools.returnToService', ['placeId' => $place->id])" target="placesList" :etag="$place->etag ?? ''">
                                            <p class="mb-0">Scans there are checked as usual again, unless an area it is inside is out of service.</p>
                                        </x-confirm-action>
                                    </x-permitted-action>
                                @elseif ($place->markedHere())
                                    <x-permitted-action operation="returnAreaToService" label="Return to service" testid="returnToService" small>
                                        <x-confirm-action :id="'return'.$loop->index" testid="returnToService" label="Return to service" :title="'Return '.$place->name.' to service?'" confirm="Return it" method="delete" tone="primary" small
                                                          :action="route('admin.areas.returnToService', ['placeId' => $place->id])" target="placesList" :etag="$place->etag ?? ''">
                                            <p class="mb-0">Scans there are checked as usual again, unless an area it is inside is out of service.</p>
                                        </x-confirm-action>
                                    </x-permitted-action>
                                @elseif ($tools)
                                    <x-permitted-action operation="takeToolOutOfService" label="Take out of service" testid="takeOutOfService" small>
                                        <a class="btn btn-sm btn-outline-danger" href="{{ route('admin.tools.outOfService', ['placeId' => $place->id]) }}" data-mh-modal data-mh-target="placesList" data-testid="takeOutOfService">Take out of service</a>
                                    </x-permitted-action>
                                @else
                                    <x-permitted-action operation="takeAreaOutOfService" label="Take out of service" testid="takeOutOfService" small>
                                        <a class="btn btn-sm btn-outline-danger" href="{{ route('admin.areas.outOfService', ['placeId' => $place->id]) }}" data-mh-modal data-mh-target="placesList" data-testid="takeOutOfService">Take out of service</a>
                                    </x-permitted-action>
                                @endif
                                @if ($tools)
                                    <x-permitted-action operation="retireTool" label="Delete" testid="retirePlace" small>
                                        <x-confirm-action :id="'retire'.$loop->index" testid="retirePlace" label="Delete" :title="'Delete '.$place->name.'?'" confirm="Delete it" method="delete" small
                                                          :action="route('admin.tools.retire', ['placeId' => $place->id])" target="placesList" :etag="$place->etag ?? ''">
                                            <p class="mb-0">It is kept in the history and can no longer be used. Move or delete its hardware first.</p>
                                        </x-confirm-action>
                                    </x-permitted-action>
                                @else
                                    @php($lacking = $retireWords[$place->id] ?? null)
                                    <x-permitted-action operation="retireArea" :when="$lacking === null" label="Delete" testid="retirePlace" small :words="$lacking ?? \App\Support\Kit\NoPermission::WORDS">
                                        <a class="btn btn-sm btn-outline-danger" href="{{ route('admin.areas.retire.confirm', ['placeId' => $place->id]) }}" data-mh-modal data-mh-target="placesList" data-testid="retirePlace">Delete</a>
                                    </x-permitted-action>
                                @endif
                            </div>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-table>
    @endif
    @if ($tools)
        <x-admin.pager :list="$toolPage" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route($routes.'index', $kept) : null" :previous="$previousCursor !== null ? route($routes.'index', [...$kept, 'cursor' => $previousCursor]) : null" :next="$nextCursor !== null ? route($routes.'index', [...$kept, 'cursor' => $nextCursor]) : null" :label="'Pages of the '.strtolower($plural)" />
    @endif
</x-card>
