{{--
    Edit requirements, on the Requires card of an area's page (App\Http\Controllers\Admin\Places\
    ShowAreaRequirements, ACC-30): $place is the area, as read, and $own its own requirements in order;
    those an area above lists are that area's and are not drawn here. Its rows are the certification
    form's (<x-repeater>, admin.certifications.requirementRow), offering two types, Agreement signed and
    ID check, the agreement chosen from $agreements; after a refusal, or a press of Add or Remove with
    script off, what was typed. A fault the server names on one row is drawn on that row, and one on the
    whole list above the rows, in its words. The form carries $etag, the area's version tag it was drawn
    with (App\Support\Admin\RecordTags). Its hidden field says it drew the rows, and Save sends them whole only where it came, with the area's certifications as they
    stand (App\Http\Controllers\Admin\Places\SetAreaRequirements). It is a form's own page
    (<x-modal-page>): the area's page opens it in a modal, and loads formFits.js, which shows each row's
    Agreement only for its type.
--}}
@use('App\ApiClient\RequirementType')
@use('App\Http\Controllers\Admin\Certifications\RequirementRows')
@use('App\Http\Controllers\Admin\Places\SetAreaRequirements')
@use('App\Support\Admin\RequirementWords')
@php
    $form = SetAreaRequirements::FORM;
    $typed = $faults->form === $form;
    $rows = RequirementRows::rows($own, $typed, (array) old(RequirementRows::FIELD, []));
    $listFault = $faults->fieldFor($form, RequirementRows::FIELD);
@endphp
<x-layouts.admin title="Edit requirements" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="'Requirements of '.$place->name" id="areaRequirementsForm" testid="areaRequirementsForm" save="Save" method="put"
                  :back="route('admin.areas.show', ['placeId' => $place->id])" :action="route('admin.areas.requirements.set', ['placeId' => $place->id])"
                  :refusal="$faults->refusalFor($form)" :etag="$etag">
        <x-slot:line>What a person must have to be in {{ $place->name }} or to use anything inside it.</x-slot:line>
        <fieldset class="mb-3" data-testid="areaRequirementsField">
            <legend class="form-label">Requirements</legend>
            <input type="hidden" name="{{ RequirementRows::DRAWN }}" value="1">
            @if ($listFault !== null)
                <div class="invalid-feedback d-block mb-2" id="{{ $form }}-requirements-error">{{ $listFault }}</div>
            @endif
            <x-repeater :name="RequirementRows::FIELD" thing="requirement" :rows="$rows" :blank="RequirementRows::BLANK" row="admin.certifications.requirementRow" testid="requirementRow"
                        :with="['form' => $form, 'faults' => $faults, 'agreements' => $agreements, 'types' => [RequirementType::Agreement, RequirementType::IdentityCheck]]" />
            <div class="form-hint" data-testid="areaRequirementsRule">{{ RequirementWords::AREA_RULE }}</div>
        </fieldset>
    </x-modal-page>
</x-layouts.admin>
