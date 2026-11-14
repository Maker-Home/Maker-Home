{{--
    The import runs (App\Http\Controllers\Admin\Imports\ShowImportRuns), each with what it did or would
    do and why it failed, and the form that starts a dry run. A real run is started from a finished dry
    run's page, behind a confirm; one person is brought up to date from their own page.
--}}
@php
    use App\ApiClient\ImportRunState;
    use App\Http\Controllers\Admin\Imports\ShowImportRun;
    use App\Support\Admin\IntegrationWords;
    $sourceAtFault = $refusal !== null && $refusal->concerns('providerId');
@endphp
<x-layouts.admin title="Imports">
    <div class="page-header d-print-none">
        <h1 class="page-title">Imports</h1>
        <p class="text-secondary mb-0">Each run reads an import source, brings only changes, and ends with a comparison with the source.</p>
    </div>

    <x-admin.feedback :refusal="$refusal" :notice="$notice" />

    <div class="row row-cards">
        @if ($mayRun)
            <div class="col-12 col-lg-6">
                <section class="card" aria-labelledby="startTitle">
                    <div class="card-header"><h2 class="card-title" id="startTitle">Start a dry run</h2></div>
                    <div class="card-body">
                        <form method="post" action="{{ route('admin.imports.start') }}" data-testid="startForm" novalidate>
                            @csrf
                            <div class="mb-3">
                                <label class="form-label required" for="startSource">Import source</label>
                                @if ($sources !== null)
                                    <select @class(['form-select', 'is-invalid' => $sourceAtFault]) id="startSource" name="providerId" required @if ($sourceAtFault) aria-invalid="true" aria-describedby="startSourceError" @endif>
                                        @foreach ($sources as $source)
                                            <option value="{{ $source->id }}" @selected(old('providerId') === $source->id)>{{ $source->name }} ({{ mb_strtolower(IntegrationWords::providerState($source->state)) }})</option>
                                        @endforeach
                                    </select>
                                @else
                                    <input type="text" @class(['form-control', 'is-invalid' => $sourceAtFault]) id="startSource" name="providerId" value="{{ old('providerId', '') }}" autocomplete="off" required aria-describedby="startSourceHint{{ $sourceAtFault ? ' startSourceError' : '' }}" @if ($sourceAtFault) aria-invalid="true" @endif>
                                    <div class="form-hint" id="startSourceHint">The import source's provider id.</div>
                                @endif
                                @if ($sourceAtFault)
                                    <div class="invalid-feedback" id="startSourceError">{{ $refusal->fields['providerId'] }}</div>
                                @endif
                            </div>
                            <p class="form-hint">A dry run writes nothing and shows what a real run would do. A real run is started from a finished dry run's page, once its counts have been read.</p>
                            <button type="submit" class="btn btn-primary">Start a dry run</button>
                        </form>
                    </div>
                </section>
            </div>
        @endif
        <div class="col-12">
            <div class="card">
                <div class="card-body">
                    <form method="get" action="{{ route('admin.imports') }}" class="row g-2 align-items-end" data-testid="runFilters">
                        <div class="col-12 col-md-4">
                            <label class="form-label" for="filterSource">Import source</label>
                            @if ($sources !== null)
                                <select class="form-select" id="filterSource" name="providerId">
                                    <option value="">Every source</option>
                                    @foreach ($sources as $source)
                                        <option value="{{ $source->id }}" @selected($providerId === $source->id)>{{ $source->name }}</option>
                                    @endforeach
                                </select>
                            @else
                                <input type="text" class="form-control" id="filterSource" name="providerId" value="{{ $providerId ?? '' }}" autocomplete="off">
                            @endif
                        </div>
                        <div class="col-12 col-md-4">
                            <label class="form-label" for="filterState">State</label>
                            <select class="form-select" id="filterState" name="state">
                                <option value="">Every state</option>
                                @foreach (ImportRunState::cases() as $case)
                                    <option value="{{ $case->value }}" @selected($state === $case)>{{ IntegrationWords::importState($case) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-12 col-md-auto">
                            <button type="submit" class="btn btn-primary w-100">Show</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-12">
            <section class="card" aria-labelledby="runsTitle">
                <div class="card-header"><h2 class="card-title" id="runsTitle">Runs</h2></div>
                @if ($runs === [])
                    <div class="card-body"><p class="mb-0" data-testid="noRuns">No run fits.</p></div>
                @else
                    <div class="table-responsive" tabindex="0" role="region" aria-label="The runs, which scroll sideways on a narrow screen">
                        <table class="table card-table table-vcenter" data-testid="runs">
                            <thead>
                                <tr>
                                    <th scope="col">Started</th>
                                    <th scope="col">Kind</th>
                                    <th scope="col">State</th>
                                    <th scope="col">Finished</th>
                                    <th scope="col">What it did</th>
                                    <th scope="col">Not placed</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($runs as $run)
                                    <tr data-testid="run">
                                        <td><a href="{{ route('admin.imports.show', ['importRunId' => $run->id]) }}">@if ($run->startedAt !== null)<x-moment :at="$run->startedAt" />@else Not yet @endif</a></td>
                                        <td>{{ $run->dryRun ? 'Dry run' : 'Real run' }}{{ $run->personId !== null ? ', one person' : '' }}</td>
                                        <td><span class="badge {{ IntegrationWords::stateBadge($run->state) }}">{{ IntegrationWords::importState($run->state) }}</span>@if ($run->failure !== null)<div class="text-danger" data-testid="runFailure">{{ $run->failure }}</div>@endif</td>
                                        <td><x-moment :at="$run->finishedAt" /></td>
                                        <td data-testid="runCounts">{{ ShowImportRun::whatItDid($run) }}</td>
                                        <td>{{ $run->unplacedCount }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                <div class="card-footer">
                    <x-admin.pager :first="$firstPage" :next="$nextPage" label="Pages of the runs" />
                </div>
            </section>
        </div>
    </div>
</x-layouts.admin>
