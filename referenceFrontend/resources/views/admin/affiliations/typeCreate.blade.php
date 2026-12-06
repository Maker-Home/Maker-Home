{{--
    A new affiliation type for a lower price (App\Http\Controllers\Admin\Affiliations\ShowCreateAffiliationType, MEM-23):
    its name and nothing else. $idempotencyKey is the key the form sends, so a second press makes no second
    type. It is a form's own page (<x-modal-page>): the list opens it in a modal, and it is a page of its own
    with script off.
--}}
@use('App\Http\Controllers\Admin\Affiliations\CreateAffiliationType')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin title="New affiliation type" width="reading">
    <x-modal-page operation="createAffiliationType" title="New affiliation type" id="affiliationType" testid="affiliationTypeForm" save="Add the affiliation type"
                  :back="route('admin.affiliationTypes.index')" :action="route('admin.affiliationTypes.store')"
                  :refusal="$faults->refusalFor(CreateAffiliationType::FORM)">
        <x-slot:line>Something a person is that gives a lower price, such as student or educator.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <x-field :form="CreateAffiliationType::FORM" :faults="$faults" field="name" label="Name" width="long" required hint="As people know it: Student, Educator." autocomplete="off" maxlength="80" />
    </x-modal-page>
</x-layouts.admin>
