{{--
    Export of an admin list (docs/design.md ADM-1, REP-7), the one way every list draws it, in the page's
    header: by itself over a list drawn with <x-list-bar>, and by <x-admin.list-report> for the others. For a
    person who may run reports it is a form that runs the list's report (`report`) with the list's filters
    as the report's parameters by their names (`parameters`) and its order (`sort`, null for the list's
    own), and gives the file (App\Http\Controllers\Admin\Reports\ExportListReport), after the dialog that
    confirms it is you for a report that names people. `list` is the list's own address, its path alone,
    which a refusal leads back to: the list shows it under its header, by the form
    App\Http\Controllers\Admin\Reports\ExportListReport::FORM. `disabledWithout` draws it for a person who
    may not run reports disabled, saying in a few words that they do not have permission for it
    (docs/codingStandards.md, Pages), in place of leaving it out.
--}}
@props(['report', 'parameters' => [], 'sort' => null, 'list', 'disabledWithout' => false])
@inject('access', 'App\Services\Admin\CurrentPerson')
@php
    $given = array_filter($parameters, static fn (?string $value): bool => $value !== null && $value !== '');
    $noPermission = \App\Support\Admin\Lists\ListBars::NO_PERMISSION;
@endphp
@if ($access->holds(\App\ApiClient\PermissionKey::ReportsReportRun))
    <form method="post" action="{{ route('admin.reports.lists.export', ['reportKey' => $report]) }}" data-testid="exportForm">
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
@elseif ($disabledWithout)
    <button type="button" class="btn btn-outline-secondary" disabled title="{{ $noPermission }}" data-testid="exportForm">Export<span class="visually-hidden">, {{ $noPermission }}</span></button>
@endif
