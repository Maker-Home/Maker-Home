{{--
    Add, on the Requires card of a tool's or an area's page (App\Http\Controllers\Admin\Certifications\
    ShowAddRequirement, CERT-2): $place is the tool or the area, $routes its pages' route names, and
    $certifications those the API gave that are not deleted and that it does not list already, with
    $certificationsRefusal where it refused. For a tool, a person must hold each one it lists to use it. For
    an area, a person who holds one attached to it, or to anything inside it, may come in; Required marks
    one that nobody enters it or uses anything inside it without, meant for the building. It is a form's
    own page (<x-modal-page>): the place's page opens it in a modal. It carries the place's version tag as
    it was read (App\Support\Admin\RecordTags).
--}}
@use('App\ApiClient\HardwareLocationType')
@use('App\Http\Controllers\Admin\Certifications\AddRequirement')
@use('App\Support\Admin\CertificationWords')
@php
    $form = AddRequirement::FORM;
    $typed = $faults->form === $form;
    $picked = (string) ($typed ? old('certificationId', '') : '');
    $area = $place->type === HardwareLocationType::Area;
@endphp
<x-layouts.admin title="Add certification" width="reading">
    <x-modal-page :operation="\App\Services\Admin\PlaceRequirements::operation($place->type)" :title="'Add a certification to '.$place->name" id="addRequirement" testid="addRequirementForm" save="Add it"
                  :back="route($routes.'show', ['placeId' => $place->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])" :action="route($routes.'requirements.add', ['placeId' => $place->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])"
                  :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $place->etag)">
        @foreach (\App\Support\Admin\Lists\OpenedFrom::kept(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <x-slot:line>
            @if ($area)
                A person who holds it, or one attached to anything inside this area, may come in.
            @else
                A person must hold it, and every other one listed here, to use this tool.
            @endif
        </x-slot:line>
        @if ($certificationsRefusal !== null)
            <x-refusal :refusal="$certificationsRefusal" />
        @endif
        @if ($certifications === [])
            <div class="mb-3">
                <label class="form-label required" for="requirementCertification">Certification</label>
                <p class="text-secondary mb-0" data-testid="noCertificationsToAdd">Every certification you may see is listed here already.</p>
                @foreach (['certificationIds', 'certifications'] as $field)
                    @if ($faults->fieldFor($form, $field) !== null)
                        <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, $field) }}</div>
                    @endif
                @endforeach
            </div>
        @else
            <x-field :form="$form" :faults="$faults" field="certificationId" id="requirementCertification" label="Certification" type="select" required :error="$faults->fieldFor($form, 'certificationIds') ?? $faults->fieldFor($form, 'certifications')">
                <option value="">Choose a certification</option>
                @foreach ($certifications as $certification)
                    <option value="{{ $certification->id }}" @selected($picked === $certification->id)>{{ $certification->name }} ({{ CertificationWords::managedFrom($certification) }})</option>
                @endforeach
            </x-field>
        @endif
        @if ($area)
            <x-field :form="$form" :faults="$faults" field="required" id="requirementRequired" label="Required" type="checkbox" value="1" :checked="$typed && old('required') === '1'" hint="Nobody enters this area, or uses anything inside it, without it, whatever else they hold. Meant for the building, such as an orientation." />
        @endif
    </x-modal-page>
</x-layouts.admin>
