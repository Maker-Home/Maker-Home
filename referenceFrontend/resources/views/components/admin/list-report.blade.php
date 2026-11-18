{{--
    Saved views and Export in the header of an admin list whose report takes the list's filters
    (docs/design.md ADM-1, REP-3, REP-7), the same for every such list. It is given the report's key
    (`report`), the list's filters as the report's parameters by their names (`filters`), and the list's own
    address, its path alone (`list`). The pages and forms it leads to are the Reports screens' own.

    For a person who keeps views: Saved views, which opens their views of the report in a modal, each a
    link that opens the list with its filters; and Save view, whose form keeps the filters shown now and
    comes back to the list. For a person who may run reports: Export, which runs the report with the
    filters and gives the file (App\Http\Controllers\Admin\Reports\ExportListReport), after the dialog
    that confirms it is you for a report that names people. The list shows Export's refusal under its
    header, by the form App\Http\Controllers\Admin\Reports\ExportListReport::FORM.

    `disabledWithout` draws each of the three for a person who may not use it, disabled and saying in a few
    words that they do not have permission for it (docs/codingStandards.md, Pages), in place of leaving it
    out.
--}}
@props(['report', 'filters' => [], 'list', 'disabledWithout' => false])
@inject('access', 'App\Services\Admin\CurrentPerson')
@php
    $given = array_filter($filters, static fn (?string $value): bool => $value !== null && $value !== '');
    $listField = \App\Http\Controllers\Admin\Reports\ListViews::LIST;
@endphp
@php($noPermission = \App\Support\Admin\Lists\ListBars::NO_PERMISSION)
@if ($access->holds(\App\ApiClient\PermissionKey::ReportsSavedViewOwn))
    <a class="btn btn-outline-secondary" href="{{ route('admin.reports.views.index', ['reportKey' => $report, $listField => $list]) }}" data-mh-modal data-testid="savedViews">Saved views</a>
    <a class="btn btn-outline-secondary" href="{{ route('admin.reports.views.create', ['reportKey' => $report, ...($given === [] ? [] : ['parameters' => $given]), $listField => $list]) }}" data-mh-modal data-testid="saveView">Save view</a>
@elseif ($disabledWithout)
    <button type="button" class="btn btn-outline-secondary" disabled title="{{ $noPermission }}" data-testid="savedViews">Saved views<span class="visually-hidden">, {{ $noPermission }}</span></button>
    <button type="button" class="btn btn-outline-secondary" disabled title="{{ $noPermission }}" data-testid="saveView">Save view<span class="visually-hidden">, {{ $noPermission }}</span></button>
@endif
@if ($access->holds(\App\ApiClient\PermissionKey::ReportsReportRun))
    <form method="post" action="{{ route('admin.reports.lists.export', ['reportKey' => $report]) }}" data-testid="exportForm">
        @csrf
        @foreach ($given as $name => $value)
            <input type="hidden" name="parameters[{{ $name }}]" value="{{ $value }}">
        @endforeach
        <input type="hidden" name="{{ $listField }}" value="{{ $list }}">
        <button type="submit" class="btn btn-outline-secondary">Export</button>
    </form>
@elseif ($disabledWithout)
    <button type="button" class="btn btn-outline-secondary" disabled title="{{ $noPermission }}" data-testid="exportForm">Export<span class="visually-hidden">, {{ $noPermission }}</span></button>
@endif
