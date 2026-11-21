{{--
    The form that updates a saved view (App\Http\Controllers\Admin\Reports\ShowChangeSavedView, ADM-1,
    REP-3): a form's own page (<x-modal-page>), which the report's page opens in a modal. It changes the
    view's name, and puts in place of what the view kept the group and the parameters the report's page
    was showing (admin.reports.viewKeeps): the view's own, or those of a run asked from it.
--}}
@php($form = \App\Http\Controllers\Admin\Reports\ChangeSavedView::FORM)
<x-layouts.admin title="Update view" width="reading">
    @include('admin.shared.done')
    <x-modal-page title="Update view" id="changeView" testid="changeViewForm" save="Update the view" method="patch"
                  :back="route('admin.reports.view', ['reportKey' => $report->key, 'savedViewId' => $view->id])"
                  :action="route('admin.reports.views.change', ['reportKey' => $report->key, 'savedViewId' => $view->id])"
                  :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $view->etag)">
        <x-slot:line>Your view of {{ $report->name }}, with the filters shown on the report's page now.</x-slot:line>
        @include('admin.shared.field', ['field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'value' => $view->name])
        @include('admin.reports.viewKeeps')
    </x-modal-page>
</x-layouts.admin>
