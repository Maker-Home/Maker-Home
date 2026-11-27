{{--
    A report's page (App\Http\Controllers\Admin\Reports\ShowReport, REP-1, REP-2, REP-3, REP-8, REP-9,
    ADM-1), drawn from what the report says of itself, for every report of the catalogue alike.

    The header leads with the actions: Saved views, which opens
    the list of their views of it in a modal, and New view, whose form keeps the group and the parameters
    shown now; with a view open ($view), Edit view and Delete view; and Export, only on a report given
    as a file (the voting roll and the accounting export, each read into another system), for a run that
    is done and whole, drawn disabled where the person may not export personal data
    (exportPersonalReportRun). A run cut short says to narrow it instead. Edit view's save
    redraws the head, the view's name and the form in place (ShowReport::VIEW); Saved views, New view,
    Delete view, Export and Run each lead to another address, so each is marked a page (data-mh-page).

    Then the form, filled from $choices (the run shown, the view open, or nothing; what was typed after a
    refusal): On for a report of one day, From and To for a report of a period, and for a report of the
    state when it is run ($readsNow) a hint line in their place that says it takes no day; each of its own
    parameters, a choice where it lists choices; Group by, over its columns that are not added up; Compare
    with the previous period where it compares periods; and Run. Beside it, Definitions: how each thing it
    shows is counted.

    Below, the run the address names ($run): its rows, a Total row, and the previous period's totals where
    asked. A run still being worked says Running, with a link to this page; the run is then a part of the
    page that public/assets/parts.js reads again by itself after $checkAgainSeconds, a set number of times
    for the run, and draws in place once it is done, with the head from the same answer, so Export stands
    there once the run is done. A run that failed says so.
--}}
@use('App\Http\Controllers\Admin\Reports\ReportChoices')
@use('App\Http\Controllers\Admin\Reports\ReportWords')
@use('App\ApiClient\ReportRunState')
@use('App\Support\Admin\Words')
@php
    $form = ReportChoices::FORM;
    $groupable = array_values(array_filter($report->columns, static fn (\App\ApiClient\ReportColumnDefinition $column): bool => ! $column->totaled));
    $waiting = $run !== null && $run->state === ReportRunState::Waiting;
    $result = $done ? $run->result : null;
@endphp
<x-layouts.admin :title="$report->name">
    <div id="reportHead" data-mh-part>
        <x-page-header :title="$report->name" :back="route('admin.reports.index')" back-label="Reports">
            {{ $report->description }}
            <x-slot:actions>
                <x-button :href="route('admin.reports.views.index', ['reportKey' => $report->key])" modal testid="savedViews" data-mh-page>Saved views</x-button>
                <x-button :href="route('admin.reports.views.create', ['reportKey' => $report->key, ...$viewQuery])" modal testid="saveView" data-mh-page>New view</x-button>
                @if ($view !== null)
                    <x-permitted-action :when="$view->yours->mayChange" label="Edit view" testid="updateView">
                        <x-button :href="route('admin.reports.views.edit', ['reportKey' => $report->key, 'savedViewId' => $view->id, ...$viewQuery])" modal :target="\App\Http\Controllers\Admin\Reports\ShowReport::VIEW" testid="updateView">Edit view</x-button>
                    </x-permitted-action>
                    <x-permitted-action :when="$view->yours->mayRemove" label="Delete view" testid="removeView">
                        <x-confirm-action id="removeView" testid="removeView" label="Delete view" title="Delete this view?" confirm="Delete" method="delete" page
                                          :action="route('admin.reports.views.remove', ['reportKey' => $report->key, 'savedViewId' => $view->id])"
                                          :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Reports\RemoveSavedView::FORM, $view->etag)">
                            <p class="mb-0">The view "{{ $view->name }}" is deleted. A schedule made from it goes on sending what it copied when it was made.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                @endif
                @if ($report->downloadable && $result !== null && ! $result->truncated)
                    <x-permitted-action operation="exportPersonalReportRun" label="Export" testid="exportForm">
                        <form method="post" action="{{ route('admin.reports.runs.export', ['reportKey' => $report->key, 'reportRunId' => $run->id]) }}" data-mh-page data-testid="exportForm">
                            @csrf
                            <x-button variant="primary">Export</x-button>
                        </form>
                    </x-permitted-action>
                @endif
            </x-slot:actions>
        </x-page-header>
    </div>
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Reports\ExportReportRun::FORM])
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Reports\RemoveSavedView::FORM])
    <div id="reportViewName" data-mh-part>
        @if ($view !== null)
            <p data-testid="viewOpen"><span class="badge bg-azure-lt">Saved view</span> {{ $view->name }}</p>
        @endif
    </div>
    <x-split>
        <x-slot:side>
            <x-card title="Definitions" id="definitionsTitle" testid="definitions">
                @if ($report->numbers === [])
                    <p class="text-secondary mb-0">This report gives no definitions.</p>
                @else
                    <dl class="mb-0">
                        @foreach ($report->numbers as $number)
                            <dt>{{ $number->name }}</dt>
                            <dd>{{ $number->definition }}</dd>
                        @endforeach
                    </dl>
                @endif
            </x-card>
        </x-slot:side>
        <x-card title="Run the report" id="runTitle" part="reportRunForm" testid="runForm">
            @include('admin.shared.formRefusal', ['form' => $form])
            <form method="post" action="{{ route('admin.reports.runs.store', ['reportKey' => $report->key]) }}" data-mh-page>
                @csrf
                @if ($view !== null)
                    <input type="hidden" name="{{ ReportChoices::VIEW }}" value="{{ $view->id }}">
                @endif
                @if ($forADay)
                    <x-field :form="$form" :faults="$faults" field="on" label="On" type="date" :value="$choices->on" hint="A past day shows what was true at the end of that day. Leave it empty for today." />
                @elseif (! $readsNow)
                    <div class="row g-2">
                        <div class="col-sm-6">
                            <x-field :form="$form" :faults="$faults" field="from" label="From" type="date" :value="$choices->from" required />
                        </div>
                        <div class="col-sm-6">
                            <x-field :form="$form" :faults="$faults" field="to" label="To" type="date" :value="$choices->to" required />
                        </div>
                    </div>
                @else
                    <p class="form-hint mb-3" data-testid="reportReadsNow">Shows things as they stand when it is run. It takes no day.</p>
                @endif
                @foreach ($report->parameters as $parameter)
                    <div data-testid="reportParameter">
                        <x-field :form="$form" :faults="$faults" :field="'parameters.'.$parameter->name" :id="'run-parameter-'.$loop->index" :label="Words::of($parameter->name)"
                                 :type="$parameter->choices !== [] ? 'select' : 'text'" :value="$choices->parameters[$parameter->name] ?? ''" :required="$parameter->required" :hint="$parameter->description" autocomplete="off"
                                 :options="$parameter->choices !== [] ? ['' => $parameter->required ? 'Choose one' : 'Any'] + collect($parameter->choices)->mapWithKeys(static fn (string $choice): array => [$choice => Words::of($choice)])->all() : null" />
                    </div>
                @endforeach
                @if ($groupable !== [])
                    <x-field :form="$form" :faults="$faults" field="groupBy" label="Group by" type="select" :value="$choices->groupBy"
                             :options="['' => 'None'] + collect($groupable)->mapWithKeys(static fn ($column): array => [$column->key => $column->title])->all()"
                             hint="One row for each value, with how many rows it holds and the sums of the columns that are added up." />
                @endif
                @if ($report->comparesPeriods)
                    <div class="mb-3">
                        <x-field :form="$form" :faults="$faults" field="comparePrevious" label="Compare with the previous period" type="checkbox" :checked="$choices->comparePrevious" />
                    </div>
                @endif
                <x-button variant="primary" testid="runReport">Run</x-button>
            </form>
        </x-card>
    </x-split>
    @if ($run !== null)
        <section class="card mt-3" aria-labelledby="resultTitle" data-testid="reportResult" id="reportResult" data-mh-part @if ($waiting) data-mh-read-again="{{ $checkAgainSeconds }}" data-mh-read-again-for="{{ $run->id }}" data-mh-target="reportHead" @endif>
            <div class="card-header">
                <h2 class="card-title" id="resultTitle">{{ ReportWords::runFor($report, $run) }}</h2>
            </div>
            @if ($waiting)
                <div class="card-body" data-testid="runWaiting" role="status">
                    <p>Running. This page updates by itself when the report is ready, and you are also told when it is.</p>
                    <x-button :href="$here">Check again</x-button>
                </div>
            @elseif ($result === null)
                <div class="card-body">
                    <div class="alert alert-danger mb-0" role="alert" data-testid="runFailed">The report could not be run. Run it again, or narrow it.</div>
                </div>
            @else
                @include('admin.reports.result', ['result' => $result, 'run' => $run, 'holdsPersonalData' => $report->holdsPersonalData])
            @endif
        </section>
    @endif
</x-layouts.admin>
