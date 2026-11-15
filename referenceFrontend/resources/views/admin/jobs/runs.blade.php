{{--
    The runs of scheduled tasks (App\Http\Controllers\Admin\Jobs\ListScheduledJobRuns): filtered by status
    with plain choices that are links, and by task with one field. A list of one scheduled task's runs
    says so, with the way back to every run. Each run is shown by its task's name in words, its status,
    and when it started and ended.
--}}
@php
    $statusNow = $filters['status'] ?? '';
    $statusWords = ['' => 'All', 'running' => 'Running', 'succeeded' => 'Succeeded', 'failed' => 'Failed'];
    $chips = [];
    foreach ($statusWords as $statusValue => $statusLabel) {
        $chips[] = ['label' => $statusLabel, 'href' => route('admin.jobs.runs', array_filter([...$filters, 'status' => $statusValue], static fn (string $given): bool => $given !== '')), 'current' => $statusNow === $statusValue];
    }
    $withoutStatus = array_filter([...$filters, 'status' => ''], static fn (string $given): bool => $given !== '');
@endphp
<x-layouts.admin title="Task runs">
    <x-page-header title="Task runs">Runs are kept for a week.</x-page-header>
    @include('admin.jobs.tabs')
    <x-chips label="Which runs" :chips="$chips" class="mb-3" />
    <x-filters :action="route('admin.jobs.runs')" id="runFilters" :active="($filters['job'] ?? '') !== '' ? 1 : 0" label="Find a task's runs">
        <div>
            <label class="form-label" for="filterJob">Task</label>
            <input type="text" @class(['form-control', 'is-invalid' => $listRefusal?->concerns('job')]) id="filterJob" name="job" value="{{ $filters['job'] ?? '' }}" spellcheck="false">
        </div>
        @if ($statusNow !== '')
            <input type="hidden" name="status" value="{{ $statusNow }}">
        @endif
    </x-filters>
    @if (($filters['scheduledJobId'] ?? '') !== '')
        <p data-testid="oneScheduledJob">The runs of one scheduled task. <a href="{{ route('admin.jobs.runs', array_diff_key($withoutStatus, ['scheduledJobId' => true])) }}">Show every run</a></p>
    @endif
    <x-card title="Runs" id="runsTitle" testid="runs" flush>
        @if ($listRefusal !== null)
            <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
        @elseif ($runs === [])
            <x-empty testid="noRuns">No runs found.</x-empty>
        @else
            <x-table label="The runs" :headings="['Task', 'Status', 'Started', 'Ended']">
                @foreach ($runs as $run)
                    @php($runStatus = is_string($run->status) ? $run->status : $run->status->value)
                    <tr data-testid="run">
                        <td>@include('admin.jobs.name', ['jobKey' => $run->job])</td>
                        <td><span @class(['badge', 'bg-success-lt' => $runStatus === 'succeeded', 'bg-danger-lt' => $runStatus === 'failed', 'bg-info-lt' => $runStatus === 'running'])>{{ $statusWords[$runStatus] ?? \App\Support\Admin\Words::of($runStatus) }}</span></td>
                        <td><x-moment :at="$run->startedAt" /></td>
                        <td><x-moment :at="$run->endedAt" /></td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <div class="card-footer">
            <x-admin.pager :next="$next" :first="$first" />
        </div>
    </x-card>
</x-layouts.admin>
