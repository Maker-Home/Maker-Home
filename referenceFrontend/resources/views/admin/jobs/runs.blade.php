{{--
    The runs of scheduled jobs (App\Http\Controllers\Admin\Jobs\ListScheduledJobRuns), filtered by job,
    by the job a person scheduled and by status.
--}}
<x-layouts.admin title="Job runs">
    <div class="page-header d-print-none">
        <h1 class="page-title">Job runs</h1>
        <p class="text-secondary mb-0">Every run of a scheduled job. Runs older than a week are purged.</p>
    </div>
    @include('admin.jobs.tabs')
    <section class="card mb-3" aria-labelledby="runsFilterTitle">
        <div class="card-header"><h2 class="card-title" id="runsFilterTitle">Which runs</h2></div>
        <div class="card-body">
            <form method="get" action="{{ route('admin.jobs.runs') }}" class="row g-2 align-items-end">
                <div class="col-12 col-md-4">
                    <label class="form-label" for="filterJob">Job</label>
                    <input type="text" @class(['form-control', 'is-invalid' => $listRefusal?->concerns('job')]) id="filterJob" name="job" value="{{ $filters['job'] ?? '' }}">
                </div>
                <div class="col-12 col-md-4">
                    <label class="form-label" for="filterScheduledJobId">Scheduled job id</label>
                    <input type="text" @class(['form-control', 'is-invalid' => $listRefusal?->concerns('scheduledJobId')]) id="filterScheduledJobId" name="scheduledJobId" value="{{ $filters['scheduledJobId'] ?? '' }}" spellcheck="false">
                </div>
                <div class="col-12 col-md-2">
                    <label class="form-label" for="filterStatus">Status</label>
                    <select class="form-select" id="filterStatus" name="status">
                        <option value="">Any</option>
                        @foreach ($statuses as $status)
                            <option value="{{ $status->value }}" @selected(($filters['status'] ?? '') === $status->value)>{{ $status->value }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-md-2">
                    <button type="submit" class="btn btn-primary w-100">Show</button>
                </div>
            </form>
        </div>
    </section>
    <section class="card" aria-labelledby="runsTitle" data-testid="runs">
        <div class="card-header"><h2 class="card-title" id="runsTitle">Runs</h2></div>
        @if ($listRefusal !== null)
            <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
        @elseif ($runs === [])
            <div class="card-body"><p class="mb-0 text-secondary">No run on this page.</p></div>
        @else
            <div class="table-responsive" tabindex="0" role="region" aria-label="The runs, which scroll sideways on a narrow screen">
                <table class="table card-table table-vcenter">
                    <thead>
                        <tr>
                            <th scope="col">Job</th>
                            <th scope="col">Status</th>
                            <th scope="col">Started</th>
                            <th scope="col">Ended</th>
                            <th scope="col">Host</th>
                            <th scope="col">Process</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($runs as $run)
                            @php $runStatus = is_string($run->status) ? $run->status : $run->status->value; @endphp
                            <tr data-testid="run">
                                <td>{{ $run->job }}</td>
                                <td><span @class(['badge', 'bg-success-lt' => $runStatus === 'succeeded', 'bg-danger-lt' => $runStatus === 'failed', 'bg-info-lt' => $runStatus === 'running'])>{{ $runStatus }}</span></td>
                                <td><x-moment :at="$run->startedAt" :zone="$zone" /></td>
                                <td><x-moment :at="$run->endedAt" :zone="$zone" /></td>
                                <td>{{ $run->host }}</td>
                                <td>{{ $run->processId }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <div class="card-footer">
            <x-admin.pager :next="$next" :first="$first" />
        </div>
    </section>
</x-layouts.admin>
