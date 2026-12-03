{{--
    A new type of proof for a lower price (App\Http\Controllers\Admin\Proofs\ShowCreateProofType, MEM-23):
    its name and nothing else. $idempotencyKey is the key the form sends, so a second press makes no second
    type. It is a form's own page (<x-modal-page>): the list opens it in a modal, and it is a page of its own
    with script off.
--}}
@use('App\Http\Controllers\Admin\Proofs\CreateProofType')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin title="New proof type" width="reading">
    <x-modal-page title="New proof type" id="proofType" testid="proofTypeForm" save="Add the proof type"
                  :back="route('admin.proofTypes.index')" :action="route('admin.proofTypes.store')"
                  :refusal="$faults->refusalFor(CreateProofType::FORM)">
        <x-slot:line>A document a person shows for a lower price, such as a student ID.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <x-field :form="CreateProofType::FORM" :faults="$faults" field="name" label="Name" required hint="As people know the document: Student ID, Educator ID." autocomplete="off" maxlength="80" />
    </x-modal-page>
</x-layouts.admin>
