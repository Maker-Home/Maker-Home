{{--
    Renaming an affiliation type for a lower price (App\Http\Controllers\Admin\Affiliations\ShowRenameAffiliationType,
    MEM-23): $type is the type as readAffiliationType answers it, whose name the field starts with. It is a form's
    own page (<x-modal-page>): the list opens it in a modal, and it is a page of its own with script off.
--}}
@use('App\Http\Controllers\Admin\Affiliations\RenameAffiliationType')
<x-layouts.admin title="Rename the affiliation type" width="reading">
    <x-modal-page operation="changeAffiliationType" title="Rename the affiliation type" id="rename" testid="renameAffiliationTypeForm" save="Save" method="patch"
                  :back="route('admin.affiliationTypes.index')" :action="route('admin.affiliationTypes.change', ['affiliationTypeId' => $type->id])"
                  :refusal="$faults->refusalFor(RenameAffiliationType::FORM)"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), RenameAffiliationType::FORM, $type->etag)">
        <x-slot:line>Now called {{ $type->name }}. Affiliations and discounts of this type show the new name.</x-slot:line>
        <x-field :form="RenameAffiliationType::FORM" :faults="$faults" field="name" label="Name" width="long" :value="$type->name" required autocomplete="off" maxlength="80" />
    </x-modal-page>
</x-layouts.admin>
