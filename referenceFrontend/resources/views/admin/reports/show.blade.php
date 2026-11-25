{{--
    A report's page (App\Http\Controllers\Admin\Reports\ShowReport, REP-1, REP-2, REP-3, REP-8, REP-9,
    ADM-1), drawn from what the report says of itself, for every report of the catalogue alike.

    The header leads with the actions: Saved views, which opens
    the list of their views of it in a modal, and Save view, whose form keeps the group and the parameters
    shown now; with a view open ($view), Update view and Delete view; and Export, only on a report given
    as a file (the voting roll and the accounting export, each read into another system), for a run that
    is done and whole, drawn disabled where the person may not export personal data
    (exportPersonalReportRun). A run cut short says to narrow it instead. Update view's save
    redraws the head, the view's name and the form in place (ShowReport::VIEW); Saved views, Save view,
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
    $refused = $faults->form === $form;
    $typed = static function (string $field, string $now) use ($refused): string {
        $old = $refused ? old($field) : null;

        return is_string($old) ? $old : $now;
    };
    $oldParameters = $refused ? old('parameters', []) : null;
    $parameterValue = static function (string $name) use ($oldParameters, $choices): string {
        if (is_array($oldParameters)) {
            return is_string($oldParameters[$name] ?? null) ? $oldParameters[$name] : '';
        }

        return $choices->parameters[$name] ?? '';
    };
    $compare = $refused ? old('comparePrevious') === '1' : $choices->comparePrevious;
    $groupable = array_values(array_filter($report->columns, static fn (\App\ApiClient\ReportColumnDefinition $column): bool => ! $column->totaled));
    $fault = static fn (string $field): ?string => $faults->fieldFor($form, $field);
    $waiting = $run !== null && $run->state === ReportRunState::Waiting;
    $result = $done ? $run->result : null;
@endphp
<x-layouts.admin :title="$report->name">
    <div id="reportHead" data-mh-part>
        <x-page-header :title="$report->name" :back="route('admin.reports.index')" back-label="Reports">
            {{ $report->description }}
            <x-slot:actions>
                <a class="btn btn-outline-secondary" href="{{ route('admin.reports.views.index', ['reportKey' => $report->key]) }}" data-mh-modal data-mh-page data-testid="savedViews">Saved views</a>
                <a class="btn btn-outline-secondary" href="{{ route('admin.reports.views.create', ['reportKey' => $report->key, ...$viewQuery]) }}" data-mh-modal data-mh-page data-testid="saveView">Save view</a>
                @if ($view !== null)
                    <x-permitted-action :when="$view->yours->mayChange" label="Update view" testid="updateView">
                        <a class="btn btn-outline-secondary" href="{{ route('admin.reports.views.edit', ['reportKey' => $report->key, 'savedViewId' => $view->id, ...$viewQuery]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Reports\ShowReport::VIEW }}" data-testid="updateView">Update view</a>
                    </x-permitted-action>
                    <x-permitted-action :when="$view->yours->mayRemove" label="Delete view" testid="removeView">
                        <x-confirm-action id="removeView" testid="removeView" label="Delete view" title="Delete this view?" confirm="Delete it" method="delete" page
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
                            <button type="submit" class="btn btn-primary">Export</button>
                        </form>
                    </x-permitted-action>
                @endif
            </x-slot:actions>
        </x-page-header>
    </div>
    @include('admin.shared.done')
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
                    @include('admin.shared.field', ['field' => 'on', 'name' => 'on', 'label' => 'On', 'type' => 'date', 'value' => $choices->on, 'hint' => 'A past day shows what was true at the end of that day. Leave it empty for today.'])
                @elseif (! $readsNow)
                    <div class="row g-2">
                        <div class="col-sm-6">
                            @include('admin.shared.field', ['field' => 'from', 'name' => 'from', 'label' => 'From', 'type' => 'date', 'required' => true, 'value' => $choices->from])
                        </div>
                        <div class="col-sm-6">
                            @include('admin.shared.field', ['field' => 'to', 'name' => 'to', 'label' => 'To', 'type' => 'date', 'required' => true, 'value' => $choices->to])
                        </div>
                    </div>
                @else
                    <p class="form-hint mb-3" data-testid="reportReadsNow">Shows things as they stand when it is run. It takes no day.</p>
                @endif
                @foreach ($report->parameters as $parameter)
                    @php
                        $field = 'parameters.'.$parameter->name;
                        $inputId = 'run-parameter-'.$loop->index;
                        $parameterFault = $fault($field);
                        $value = $parameterValue($parameter->name);
                    @endphp
                    <div class="mb-3" data-testid="reportParameter">
                        <label @class(['form-label', 'required' => $parameter->required]) for="{{ $inputId }}">{{ Words::of($parameter->name) }}</label>
                        @if ($parameter->choices !== [])
                            <select @class(['form-select', 'is-invalid' => $parameterFault !== null]) id="{{ $inputId }}" name="parameters[{{ $parameter->name }}]" aria-describedby="{{ $inputId }}-hint{{ $parameterFault !== null ? ' '.$inputId.'-error' : '' }}" @if ($parameter->required) required @endif>
                                <option value="" @selected($value === '')>{{ $parameter->required ? 'Choose one' : 'Any' }}</option>
                                @foreach ($parameter->choices as $choice)
                                    <option value="{{ $choice }}" @selected($value === $choice)>{{ Words::of($choice) }}</option>
                                @endforeach
                            </select>
                        @else
                            <input type="text" @class(['form-control', 'is-invalid' => $parameterFault !== null]) id="{{ $inputId }}" name="parameters[{{ $parameter->name }}]" value="{{ $value }}" autocomplete="off" aria-describedby="{{ $inputId }}-hint{{ $parameterFault !== null ? ' '.$inputId.'-error' : '' }}" @if ($parameter->required) required @endif>
                        @endif
                        <div class="form-hint" id="{{ $inputId }}-hint">{{ $parameter->description }}</div>
                        @if ($parameterFault !== null)
                            <div class="invalid-feedback d-block" id="{{ $inputId }}-error">{{ $parameterFault }}</div>
                        @endif
                    </div>
                @endforeach
                @if ($groupable !== [])
                    @php($groupFault = $fault('groupBy'))
                    @php($group = $typed('groupBy', $choices->groupBy))
                    <div class="mb-3">
                        <label class="form-label" for="run-groupBy">Group by</label>
                        <select @class(['form-select', 'is-invalid' => $groupFault !== null]) id="run-groupBy" name="groupBy" aria-describedby="run-groupBy-hint{{ $groupFault !== null ? ' run-groupBy-error' : '' }}">
                            <option value="" @selected($group === '')>None</option>
                            @foreach ($groupable as $column)
                                <option value="{{ $column->key }}" @selected($group === $column->key)>{{ $column->title }}</option>
                            @endforeach
                        </select>
                        <div class="form-hint" id="run-groupBy-hint">One row for each value, with how many rows it holds and the sums of the columns that are added up.</div>
                        @if ($groupFault !== null)
                            <div class="invalid-feedback" id="run-groupBy-error">{{ $groupFault }}</div>
                        @endif
                    </div>
                @endif
                @if ($report->comparesPeriods)
                    <label class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="comparePrevious" value="1" @checked($compare)>
                        <span class="form-check-label">Compare with the previous period</span>
                    </label>
                @endif
                <button type="submit" class="btn btn-primary" data-testid="runReport">Run</button>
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
                    <a class="btn btn-outline-secondary" href="{{ $here }}">Check again</a>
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
