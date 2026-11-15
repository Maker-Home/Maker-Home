{{--
    A new person, with no sign-in (App\Http\Controllers\Admin\People\ShowCreatePerson, MEM-1). It is a
    form's own page (<x-modal-page>): the list of people opens it in a modal, and it is a page of its own
    with script off. A refusal comes back to this page (App\Http\Controllers\Admin\People\CreatePerson),
    so the modal draws the form again with the API's words and what was typed. $idempotencyKey is the key
    the form sends, so a second press makes no second person.
--}}
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin title="New person">
    @include('admin.shared.done')
    <x-modal-page title="New person" id="create" testid="createPerson" save="Add the person"
                  :back="route('admin.people.index')"
                  :action="route('admin.people.store')"
                  :refusal="$faults->refusalFor('create')">
        <x-slot:line>They get no sign-in. One can be given from their page.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @include('admin.shared.field', ['form' => 'create', 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off'])
        @include('admin.shared.field', ['form' => 'create', 'field' => 'dateOfBirth', 'name' => 'dateOfBirth', 'label' => 'Date of birth', 'type' => 'date', 'autocomplete' => 'off'])
        @include('admin.people.detailsFields', ['form' => 'create', 'person' => null])
    </x-modal-page>
</x-layouts.admin>
