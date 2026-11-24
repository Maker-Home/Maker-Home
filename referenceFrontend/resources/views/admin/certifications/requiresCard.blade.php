{{--
    The Requires card of a tool's page or an area's (CERT-2), drawn by admin.places.show with one line:
    $place as read, whose requirements are its own certifications and those an area above marks as
    required, and nothing is drawn where the read left them out. Each of its own names the certification,
    with a link to its page where the caller may see certifications ($links, by the certification's id), and
    for an area whether it marks it as required; Remove, an "are you sure" on its row, and Add in the head,
    for a place not deleted, each drawn disabled, with the kit's sentence, where $mayManage says the caller
    may not manage the place. Each from above names the area that marks it as required, which is that
    area's to change. The card is a part of the place's page (placeRequires): Add's save and Remove
    redraw it in place, with the page's head (ShowPlace::REQUIRES), each carrying the place's version tag
    as it was read (App\Support\Admin\RecordTags), and Remove's refusal is drawn in it, in the server's words. Remove keeps its "are
    you sure", since what it takes away is added again only by another form. It is drawn empty where the
    read left the requirements out.

    The card then lists the place's Requirements (ACC-30), where its read gave them: each with its type and,
    for an agreement signed, the document's title linked to its page; an area's own first, "This area", then
    each from an area above, read only, "From" and that area's name linked to its page; or None. A tool lists
    none of its own: each row is from its area, an area above, or an area at the top, read only, and a tool
    has no form for them. Edit requirements, for an area not deleted, opens admin.places.requirementsForm in a
    modal, whose save redraws the card in place (ShowPlace::REQUIRES), and is drawn disabled, with the kit's
    sentence, where $mayManage says the caller may not manage the area. A sentence under them says what they
    ask, and where.
--}}
@inject('access', 'App\Services\Admin\CurrentPerson')
@use('App\ApiClient\HardwareLocationType')
@use('App\Http\Controllers\Admin\Certifications\RemoveRequirement')
@use('App\Services\Admin\PlaceRequirements')
@use('App\Support\Admin\PlaceWords')
@use('App\Support\Admin\RequirementWords')
@if ($place->requirements !== null)
    @php
        $routes = PlaceWords::routes($place->type);
        $area = $place->type === HardwareLocationType::Area;
        $own = PlaceRequirements::ownRows($place);
        $above = PlaceRequirements::fromAbove($place);
        $changeable = ! $place->retired;
        $setOperation = $area ? 'setAreaRequirements' : 'setToolRequirements';
        $links = $access->mayCall('readCertification')
            ? array_column(array_map(static fn ($requirement): array => [$requirement->certification->id, route('admin.certifications.show', ['certificationId' => $requirement->certification->id])], [...$own, ...$above]), 1, 0)
            : [];
    @endphp
    <section id="placeRequires" data-mh-part class="card" aria-labelledby="placeRequiresTitle" data-testid="placeRequires">
        <div class="card-header">
            <h2 class="card-title" id="placeRequiresTitle">Requires</h2>
            @if ($changeable)
                <div class="card-actions">
                    <x-permitted-action :operation="$setOperation" label="Add" testid="addRequirement">
                        <a class="btn btn-outline-primary" href="{{ route($routes.'requirements.new', ['placeId' => $place->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Places\ShowPlace::REQUIRES }}" data-testid="addRequirement">Add</a>
                    </x-permitted-action>
                </div>
            @endif
        </div>
        @if ($faults->refusalFor(RemoveRequirement::FORM) !== null)
            <div class="card-body pb-0">@include('admin.shared.formRefusal', ['form' => RemoveRequirement::FORM])</div>
        @endif
        @if ($own === [] && $above === [])
            <x-empty testid="noRequirements">{{ $area ? 'No certification is attached to this area.' : 'This tool requires no certification.' }}</x-empty>
        @else
            <x-table label="Requires" :headings="[...['Certification', $area ? 'Required' : 'From'], ...($changeable ? ['Remove'] : [])]" :actions="$changeable">
                @foreach ($own as $requirement)
                    <tr data-testid="ownRequirement">
                        <td>
                            @if (isset($links[$requirement->certification->id]))
                                <a href="{{ $links[$requirement->certification->id] }}">{{ $requirement->certification->name }}</a>
                            @else
                                {{ $requirement->certification->name }}
                            @endif
                        </td>
                        <td data-testid="requirementRequired">{{ $area ? ($requirement->required ? 'Yes' : 'No') : 'This tool' }}</td>
                        @if ($changeable)
                            <td>
                                <x-permitted-action :operation="$setOperation" label="Remove" testid="removeRequirement" small>
                                    <x-confirm-action :id="'removeRequirement'.$loop->index" testid="removeRequirement" label="Remove" small :title="'Remove '.$requirement->certification->name.' from '.$place->name.'?'" confirm="Remove it" method="delete" :target="\App\Http\Controllers\Admin\Places\ShowPlace::REQUIRES"
                                                      :action="route($routes.'requirements.remove', ['placeId' => $place->id, 'certificationId' => $requirement->certification->id])"
                                                      :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Certifications\RemoveRequirement::FORM, $place->etag)">
                                        <p class="mb-0">It is no longer asked here from the next scan.</p>
                                    </x-confirm-action>
                                </x-permitted-action>
                            </td>
                        @endif
                    </tr>
                @endforeach
                @foreach ($above as $requirement)
                    <tr data-testid="requirementFromAbove">
                        <td>
                            @if (isset($links[$requirement->certification->id]))
                                <a href="{{ $links[$requirement->certification->id] }}">{{ $requirement->certification->name }}</a>
                            @else
                                {{ $requirement->certification->name }}
                            @endif
                        </td>
                        <td data-testid="requirementFrom">{{ ($area ? 'Yes, by ' : 'Required by ').$requirement->area?->name }}</td>
                        @if ($changeable)
                            <td></td>
                        @endif
                    </tr>
                @endforeach
            </x-table>
        @endif
        @if ($area)
            <div class="card-body pt-0 form-hint" data-testid="requiresRule">A person who holds one attached here, or to a tool or an area inside, may come in. A required one is asked of everyone.</div>
        @endif
        @if ($place->areaRequirements !== null)
            <div class="card-body border-top" data-testid="areaRequirements">
                <div class="d-flex align-items-center mb-2">
                    <h3 class="card-title mb-0" id="areaRequirementsTitle">Requirements</h3>
                    @if ($area && $changeable)
                        <div class="ms-auto">
                            <x-permitted-action operation="setAreaRequirements" label="Edit requirements" testid="editAreaRequirements">
                                <a class="btn btn-outline-primary" href="{{ route('admin.areas.requirements.edit', ['placeId' => $place->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Places\ShowPlace::REQUIRES }}" data-testid="editAreaRequirements">Edit requirements</a>
                            </x-permitted-action>
                        </div>
                    @endif
                </div>
                @if ($place->areaRequirements === [])
                    <p class="mb-2" data-testid="areaRequirementsNone">None</p>
                @else
                    <x-table label="Requirements" :headings="['Type', 'Agreement', 'From']">
                        @foreach ($place->areaRequirements as $requirement)
                            <tr data-testid="{{ $requirement->from === null ? 'ownAreaRequirement' : 'areaRequirementFromAbove' }}">
                                <td>{{ RequirementWords::type($requirement->type) }}</td>
                                <td>
                                    @if ($requirement->document !== null)
                                        <a href="{{ route('admin.documents.show', ['documentId' => $requirement->document->id]) }}">{{ $requirement->document->title }}</a>
                                    @endif
                                </td>
                                <td data-testid="areaRequirementFrom">
                                    @if ($requirement->from === null)
                                        This area
                                    @else
                                        From <a href="{{ route('admin.areas.show', ['placeId' => $requirement->from->id]) }}">{{ $requirement->from->name }}</a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <div class="form-hint" data-testid="areaRequirementsRule">{{ RequirementWords::AREA_RULE }}</div>
            </div>
        @endif
    </section>
@else
    <div id="placeRequires" data-mh-part></div>
@endif
