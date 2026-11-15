{{--
    A new category of event (App\Http\Controllers\Admin\EventCategories\ShowCreateEventCategory, EVT-29):
    its name and nothing else. $idempotencyKey is the key the form sends, so a second press makes no second
    category. It is a form's own page (<x-modal-page>): the list opens it in a modal, and it is a page of
    its own with script off.
--}}
@use('App\Http\Controllers\Admin\EventCategories\CreateEventCategory')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin title="New category" width="reading">
    <x-modal-page title="New category" id="category" testid="categoryForm" save="Add the category"
                  :back="route('admin.eventCategories.index')" :action="route('admin.eventCategories.store')"
                  :refusal="$faults->refusalFor(CreateEventCategory::FORM)">
        <x-slot:line>The calendar offers it as a choice, so a person can see only the events in it.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @include('admin.shared.field', ['form' => CreateEventCategory::FORM, 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'hint' => 'A short word or two a person would look for.'])
    </x-modal-page>
</x-layouts.admin>
