{{--
    Export of an admin list (docs/design.md ADM-1, REP-7), the one way every list draws it, in the page's
    header, over a list drawn with <x-list-bar>. For a
    person who may run reports it is a form that runs the list's report (`report`) with the list's filters
    as the report's parameters by their names (`parameters`) and its order (`sort`, null for the list's
    own), and gives the file (App\Http\Controllers\Admin\Reports\ExportListReport), after the dialog that
    confirms it is you for a report that names people. `list` is the list's own address, its path alone,
    which a refusal leads back to: the list shows it under its header, by the form
    App\Http\Controllers\Admin\Reports\ExportListReport::FORM. For a person who may not run reports it is
    drawn disabled, saying in a few words that they do not have permission for it (docs/codingStandards.md, Pages).
    It is a part of the page, `listExport`, which the bar's Apply, views and Clear all redraw with the list,
    so it exports what the list shows (public/assets/parts.js); its form is a page of its own, a download.
--}}
@props(['report', 'parameters' => [], 'sort' => null, 'list'])
@inject('access', 'App\Services\Admin\CurrentPerson')
@php
    $given = array_filter($parameters, static fn (?string $value): bool => $value !== null && $value !== '');
@endphp
<div id="{{ \App\Support\Admin\Lists\ListBar::EXPORT }}" data-mh-part>
<x-permitted-action :when="$access->holds(\App\ApiClient\PermissionKey::ReportsReportRun)" label="Export" testid="exportForm">
    <form method="post" action="{{ route('admin.reports.lists.export', ['reportKey' => $report]) }}" data-testid="exportForm" data-mh-page>
        @csrf
        @foreach ($given as $name => $value)
            <input type="hidden" name="parameters[{{ $name }}]" value="{{ $value }}">
        @endforeach
        @if ($sort !== null && $sort !== '')
            <input type="hidden" name="sort" value="{{ $sort }}">
        @endif
        <input type="hidden" name="{{ \App\Http\Controllers\Admin\Reports\ListViews::LIST }}" value="{{ $list }}">
        <button type="submit" class="btn btn-outline-secondary">Export</button>
    </form>
</x-permitted-action>
</div>
