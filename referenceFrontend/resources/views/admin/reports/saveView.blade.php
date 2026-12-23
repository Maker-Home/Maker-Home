{{--
    The form that saves a view of a report (ADM-1, REP-3), a page of its own that the report's page opens in a
    modal. It takes a name and keeps the group and the parameters the report's page was showing, with the
    idempotency key the page drew, so a second press saves no second view.
--}}
@use('App\Support\Admin\IdempotencyKeys')
@php($form = \App\Http\Controllers\Admin\Reports\CreateSavedView::FORM)
<x-layouts.admin title="New view" width="reading">
    <x-modal-page operation="createSavedView" :relationships="[\App\ApiClient\Relationship::Own]" title="New view" id="saveView" testid="saveViewForm" save="Create"
                  :back="route('admin.reports.show', ['reportKey' => $report->key])" :action="route('admin.reports.views.store', ['reportKey' => $report->key])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>A view of {{ $report->name }} that only you see, to open again with the same filters.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <x-field :form="$form" :faults="$faults" field="name" label="Name" width="medium" required autocomplete="off" />
        @include('admin.reports.viewKeeps')
    </x-modal-page>
</x-layouts.admin>
