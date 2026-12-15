{{--
    A new category of session (App\Http\Controllers\Admin\Categories\ShowCreateCategory, EVT-29):
    its name and nothing else. $idempotencyKey is the key the form sends, so a second press makes no second
    category. It is a form's own page (<x-modal-page>): the list opens it in a modal, and it is a page of
    its own with script off.
--}}
@use('App\Http\Controllers\Admin\Categories\CreateCategory')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin title="New category" width="reading">
    <x-modal-page operation="createCategory" title="New category" id="category" testid="categoryForm" save="Add the category"
                  :back="route('admin.categories.index')" :action="route('admin.categories.store')"
                  :refusal="$faults->refusalFor(CreateCategory::FORM)">
        <x-slot:line>The calendar offers it as a choice, so a person can see only the sessions in it.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <x-field :form="CreateCategory::FORM" :faults="$faults" field="name" label="Name" width="medium" required hint="A short word or two a person would look for." autocomplete="off" />
    </x-modal-page>
</x-layouts.admin>
