{{--
    Save as new view (App\Http\Controllers\Admin\Lists\ShowSaveListView, ADM-1, REP-3): a form's own page
    (<x-modal-page>), which a list's Views menu opens in a modal. It takes a name and whether the view is
    shared with everyone who can open the list, ticked to start, and carries the list's address ($list),
    whose filters and order it saves. $back is the list, for Cancel. $idempotencyKey is the key the form
    sends, so a second press saves no second view. After a refusal what was entered is put back.
--}}
@use('App\Http\Controllers\Admin\Lists\SaveListView')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = SaveListView::FORM;
    $shared = $faults->form === $form ? old(SaveListView::SHARED) === '1' : true;
@endphp
<x-layouts.admin title="Save as new view" width="reading">
    <x-modal-page operation="createSavedView" :relationships="[\App\ApiClient\Relationship::Own]" title="Save as new view" id="saveListView" testid="saveListViewForm" save="Save"
                  :back="$back" :action="route('admin.listViews.store')" :refusal="$faults->refusalFor($form)">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ \App\Support\Admin\Lists\ListAddress::FIELD }}" value="{{ $list }}">
        <x-field :form="$form" :faults="$faults" field="name" label="Name" width="medium" required autocomplete="off" />
        @include('admin.lists.shared', ['shared' => $shared])
    </x-modal-page>
</x-layouts.admin>
