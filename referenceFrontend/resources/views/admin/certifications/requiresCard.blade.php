{{--
    The card of the certifications a tool or an area requires (CERT-2), in the section Requires of its page
    (admin.places.show), drawn with one line: $place as read, whose requirements are its own certifications and
    those an area above marks as required, and nothing is drawn where the read left them out. Each of its own
    names the certification, with a link to its page where the caller may see certifications ($links, by the
    certification's id), and for an area whether it marks it as required; Remove, an "are you sure" on its row,
    and Add in the head, for a place not deleted, each drawn disabled, with the kit's sentence, where the caller
    may not set the place's certifications. Each from above names the area that marks it as required, which
    is that area's to change. The card is a part of the place's page (placeRequires): Add's save and Remove
    redraw it in place, with the page's head (ShowPlace::REQUIRES), each carrying the place's version tag as it
    was read (App\Support\Admin\RecordTags), and Remove's refusal is drawn in it, in the server's words. The
    page renews, so the open form takes the new tag. Remove keeps its "are you sure", since what it takes away
    is added again only by another form. Every address keeps the list the page was opened from ($kept). It is
    drawn empty where the read left the requirements out.

    For a tool, the card then lists the requirements it takes from its area, agreements signed and the ID
    check, where its read gave them, read only: each with its type, for an agreement signed the document's
    title linked to its page, and "From" and the area's name linked to its page; or None. A tool lists none of
    its own. An area's own requirements are a group of its page's form, and those from above stand there.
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
            <h3 class="card-title" id="placeRequiresTitle">Certifications</h3>
            @if ($changeable)
                <div class="card-actions">
                    <x-permitted-action :operation="$setOperation" label="Add" testid="addRequirement">
                        <x-button :href="route($routes.'requirements.new', ['placeId' => $place->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\Places\ShowPlace::REQUIRES" testid="addRequirement">Add</x-button>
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
                                                      :action="route($routes.'requirements.remove', ['placeId' => $place->id, 'certificationId' => $requirement->certification->id, ...$kept])"
                                                      :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Certifications\RemoveRequirement::FORM, $place->etag)">
                                        <x-slot:fields>@foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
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
        @if (! $area && $place->areaRequirements !== null)
            <div class="card-body border-top" data-testid="toolAreaRequirements">
                <h4 class="card-title mb-2" id="areaRequirementsTitle">Requirements</h4>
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
