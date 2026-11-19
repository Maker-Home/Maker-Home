{{--
    Saved views and Export in the header of an admin list whose report takes the list's filters
    (docs/design.md ADM-1, REP-3, REP-7), the same for every such list that is not drawn with the list's
    bar (<x-list-bar>, whose Views menu holds the saved views). It is given the report's key (`report`), the list's
    filters as the report's parameters by their names (`filters`), and the list's own address, its path
    alone (`list`). The pages and forms it leads to are the Reports screens' own.

    Saved views, which opens the person's views of the report in a modal, each a link that opens the list
    with its filters; Save view, whose form keeps the filters shown now and comes back to the list; and
    Export (<x-admin.list-export>). Both views' pages first read the report, which asks for the permission
    to run reports: for a person without it, all three are drawn disabled, saying in a few words that they
    do not have permission for them (docs/codingStandards.md, Pages).
--}}
@props(['report', 'filters' => [], 'list'])
@inject('access', 'App\Services\Admin\CurrentPerson')
@php
    $given = array_filter($filters, static fn (?string $value): bool => $value !== null && $value !== '');
    $listField = \App\Http\Controllers\Admin\Reports\ListViews::LIST;
    $runsReports = $access->holds(\App\ApiClient\PermissionKey::ReportsReportRun);
@endphp
<x-permitted-action :when="$runsReports" label="Saved views" testid="savedViews">
    <a class="btn btn-outline-secondary" href="{{ route('admin.reports.views.index', ['reportKey' => $report, $listField => $list]) }}" data-mh-modal data-testid="savedViews">Saved views</a>
</x-permitted-action>
<x-permitted-action :when="$runsReports" label="Save view" testid="saveView">
    <a class="btn btn-outline-secondary" href="{{ route('admin.reports.views.create', ['reportKey' => $report, ...($given === [] ? [] : ['parameters' => $given]), $listField => $list]) }}" data-mh-modal data-testid="saveView">Save view</a>
</x-permitted-action>
<x-admin.list-export :report="$report" :parameters="$given" :list="$list" />
