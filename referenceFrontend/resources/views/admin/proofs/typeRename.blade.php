{{--
    Renaming a type of proof for a lower price (App\Http\Controllers\Admin\Proofs\ShowRenameProofType,
    MEM-23): $type is the type as readProofType answers it, whose name the field starts with. It is a form's
    own page (<x-modal-page>): the list opens it in a modal, and it is a page of its own with script off.
--}}
@use('App\Http\Controllers\Admin\Proofs\RenameProofType')
<x-layouts.admin title="Rename the proof type" width="reading">
    <x-modal-page title="Rename the proof type" id="rename" testid="renameProofTypeForm" save="Save" method="patch"
                  :back="route('admin.proofTypes.index')" :action="route('admin.proofTypes.change', ['proofTypeId' => $type->id])"
                  :refusal="$faults->refusalFor(RenameProofType::FORM)"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), RenameProofType::FORM, $type->etag)">
        <x-slot:line>Now called {{ $type->name }}. Proofs and discounts of this type show the new name.</x-slot:line>
        <x-field :form="RenameProofType::FORM" :faults="$faults" field="name" label="Name" :value="$type->name" required autocomplete="off" maxlength="80" />
    </x-modal-page>
</x-layouts.admin>
