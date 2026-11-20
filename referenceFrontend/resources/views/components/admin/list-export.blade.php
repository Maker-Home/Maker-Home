{{--
    Export of an admin list (docs/design.md ADM-1, REP-7), the one way every list draws it, in the page's
    header, or in the head of the card that holds a list on a record's page, over a list drawn with
    <x-list-bar>. It takes the bar's Export whole (`export`, an App\Support\Admin\Lists\BarExport). Where the
    person may run the list's report it is a form that runs it (`report`) with the list's filters as the
    report's parameters by their names (`parameters`) and its order (`sort`, null for the list's own), and
    gives the file (App\Http\Controllers\Admin\Reports\ExportListReport), after the dialog that confirms it
    is you for a report that names people. `list` is the list's own address, its path alone, which a
    refusal leads back to: the list shows it under its header, by the form
    App\Http\Controllers\Admin\Reports\ExportListReport::FORM. Where the person may not run it (`mayRun`: they
    do not hold the permission that runs reports, or the API's catalogue of the reports they may run leaves
    it out) it is drawn disabled, saying in a few words that they do not have permission for it, and its
    form is not drawn (docs/codingStandards.md, Pages).
    It is a part of the page, `listExport`, which the bar's Apply, views and Clear all redraw with the list,
    so it exports what the list shows (public/assets/parts.js); its form is a page of its own, a download.
--}}
@props(['export'])
@php
    $given = array_filter($export->parameters, static fn (?string $value): bool => $value !== null && $value !== '');
@endphp
<div id="{{ \App\Support\Admin\Lists\ListBar::EXPORT }}" data-mh-part>
<x-permitted-action :when="$export->mayRun" label="Export" testid="exportForm">
    <form method="post" action="{{ route('admin.reports.lists.export', ['reportKey' => $export->report]) }}" data-testid="exportForm" data-mh-page>
        @csrf
        @foreach ($given as $name => $value)
            <input type="hidden" name="parameters[{{ $name }}]" value="{{ $value }}">
        @endforeach
        @if ($export->sort !== null && $export->sort !== '')
            <input type="hidden" name="sort" value="{{ $export->sort }}">
        @endif
        <input type="hidden" name="{{ \App\Http\Controllers\Admin\Reports\ListViews::LIST }}" value="{{ $export->list }}">
        <button type="submit" class="btn btn-outline-secondary">Export</button>
    </form>
</x-permitted-action>
</div>
