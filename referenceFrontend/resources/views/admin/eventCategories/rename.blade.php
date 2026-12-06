{{--
    Renaming a category of event (App\Http\Controllers\Admin\EventCategories\ShowRenameEventCategory,
    EVT-29): $category is the category as the API's list answers it, whose name the field starts with. It
    is a form's own page (<x-modal-page>): the list opens it in a modal, and it is a page of its own with
    script off.
--}}
@use('App\Http\Controllers\Admin\EventCategories\RenameEventCategory')
<x-layouts.admin title="Rename the category" width="reading">
    <x-modal-page operation="changeEventCategory" title="Rename the category" id="rename" testid="renameCategoryForm" save="Save" method="patch"
                  :back="route('admin.eventCategories.index')" :action="route('admin.eventCategories.change', ['eventCategoryId' => $category->id])"
                  :refusal="$faults->refusalFor(RenameEventCategory::FORM)"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), RenameEventCategory::FORM, $category->etag)">
        <x-slot:line>Now called {{ $category->name }}. Events in it show the new name.</x-slot:line>
        <x-field :form="RenameEventCategory::FORM" :faults="$faults" field="name" label="Name" width="medium" :value="$category->name" required autocomplete="off" />
    </x-modal-page>
</x-layouts.admin>
