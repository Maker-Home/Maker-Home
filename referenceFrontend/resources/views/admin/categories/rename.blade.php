{{--
    Renaming a category of session (App\Http\Controllers\Admin\Categories\ShowRenameCategory,
    EVT-29): $category is the category as the API's list answers it, whose name the field starts with. It
    is a form's own page (<x-modal-page>): the list opens it in a modal, and it is a page of its own with
    script off.
--}}
@use('App\Http\Controllers\Admin\Categories\RenameCategory')
<x-layouts.admin title="Rename the category" width="reading">
    <x-modal-page operation="changeCategory" title="Rename the category" id="rename" testid="renameCategoryForm" save="Save" method="patch"
                  :back="route('admin.categories.index')" :action="route('admin.categories.change', ['categoryId' => $category->id])"
                  :refusal="$faults->refusalFor(RenameCategory::FORM)"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), RenameCategory::FORM, $category->etag)">
        <x-slot:line>Now called {{ $category->name }}. Sessions in it show the new name.</x-slot:line>
        <x-field :form="RenameCategory::FORM" :faults="$faults" field="name" label="Name" width="medium" :value="$category->name" required autocomplete="off" />
    </x-modal-page>
</x-layouts.admin>
