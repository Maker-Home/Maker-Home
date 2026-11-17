{{--
    The form that saves a view of a report (App\Http\Controllers\Admin\Reports\ShowSaveView, ADM-1, REP-3):
    a form's own page (<x-modal-page>), which the report's page opens in a modal. It takes a name, and
    keeps the group and the parameters the report's page was showing (admin.reports.viewKeeps). Saved from
    an admin list ($list, its address), it keeps the list's filters and goes back to the list.
    $idempotencyKey is the key the form sends, so a second press saves no second view.
--}}
@use('App\Support\Admin\IdempotencyKeys')
@php($form = \App\Http\Controllers\Admin\Reports\CreateSavedView::FORM)
<x-layouts.admin title="Save view" width="reading">
    @include('admin.shared.done')
    <x-modal-page title="Save view" id="saveView" testid="saveViewForm" save="Save the view"
                  :back="$list ?? route('admin.reports.show', ['reportKey' => $report->key])" :action="route('admin.reports.views.store', ['reportKey' => $report->key])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>A view of {{ $report->name }} that only you see, to open again with the same filters.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @if ($list !== null)
            <input type="hidden" name="{{ \App\Http\Controllers\Admin\Reports\ListViews::LIST }}" value="{{ $list }}">
        @endif
        @include('admin.shared.field', ['field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off'])
        @include('admin.reports.viewKeeps')
    </x-modal-page>
</x-layouts.admin>
