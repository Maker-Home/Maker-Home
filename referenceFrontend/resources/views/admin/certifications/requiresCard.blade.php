{{--
    The Requires card of a tool's page or an area's (CERT-2), drawn by admin.places.show with one line:
    $place as read, whose requirements are its own certifications and those an area above marks as
    required, and nothing is drawn where the read left them out. Each of its own names the certification,
    with a link to its page where the caller may see certifications, and for an area whether it marks it as
    required; Remove, an "are you sure" on its row, and Add in the head, where $mayManage says the caller may
    manage the place and it is not deleted. Each from above names the area that marks it as required, which
    is that area's to change.
--}}
@inject('access', 'App\Services\Admin\CurrentPerson')
@use('App\ApiClient\HardwareLocationType')
@use('App\ApiClient\PermissionKey')
@use('App\Services\Admin\PlaceRequirements')
@use('App\Support\Admin\PlaceWords')
@if ($place->requirements !== null)
    @php
        $routes = PlaceWords::routes($place->type);
        $area = $place->type === HardwareLocationType::Area;
        $own = PlaceRequirements::ownRows($place);
        $above = PlaceRequirements::fromAbove($place);
        $mayChange = $mayManage && ! $place->retired;
        $mayOpen = $access->holds(PermissionKey::CertificationsCertificationView);
    @endphp
    <section class="card" aria-labelledby="placeRequiresTitle" data-testid="placeRequires">
        <div class="card-header">
            <h2 class="card-title" id="placeRequiresTitle">Requires</h2>
            @if ($mayChange)
                <div class="card-actions"><a class="btn btn-outline-primary" href="{{ route($routes.'requirements.new', ['placeId' => $place->id]) }}" data-mh-modal data-testid="addRequirement">Add</a></div>
            @endif
        </div>
        @if ($own === [] && $above === [])
            <x-empty testid="noRequirements">{{ $area ? 'No certification is attached to this area.' : 'This tool requires no certification.' }}</x-empty>
        @else
            <x-table label="Requires" :headings="[...['Certification', $area ? 'Required' : 'From'], ...($mayChange ? ['Remove'] : [])]" :actions="$mayChange">
                @foreach ($own as $requirement)
                    <tr data-testid="ownRequirement">
                        <td>
                            @if ($mayOpen)
                                <a href="{{ route('admin.certifications.show', ['certificationId' => $requirement->certification->id]) }}">{{ $requirement->certification->name }}</a>
                            @else
                                {{ $requirement->certification->name }}
                            @endif
                        </td>
                        <td data-testid="requirementRequired">{{ $area ? ($requirement->required ? 'Yes' : 'No') : 'This tool' }}</td>
                        @if ($mayChange)
                            <td>
                                <x-confirm-action :id="'removeRequirement'.$loop->index" testid="removeRequirement" label="Remove" small :title="'Remove '.$requirement->certification->name.' from '.$place->name.'?'" confirm="Remove it" method="delete"
                                                  :action="route($routes.'requirements.remove', ['placeId' => $place->id, 'certificationId' => $requirement->certification->id])">
                                    <p class="mb-0">It is no longer asked here from the next scan.</p>
                                </x-confirm-action>
                            </td>
                        @endif
                    </tr>
                @endforeach
                @foreach ($above as $requirement)
                    <tr data-testid="requirementFromAbove">
                        <td>
                            @if ($mayOpen)
                                <a href="{{ route('admin.certifications.show', ['certificationId' => $requirement->certification->id]) }}">{{ $requirement->certification->name }}</a>
                            @else
                                {{ $requirement->certification->name }}
                            @endif
                        </td>
                        <td data-testid="requirementFrom">{{ ($area ? 'Yes, by ' : 'Required by ').$requirement->area?->name }}</td>
                        @if ($mayChange)
                            <td></td>
                        @endif
                    </tr>
                @endforeach
            </x-table>
        @endif
        @if ($area)
            <div class="card-footer form-hint" data-testid="requiresRule">A person who holds one attached here, or to a tool or an area inside, may come in. A required one is asked of everyone.</div>
        @endif
    </section>
@endif
