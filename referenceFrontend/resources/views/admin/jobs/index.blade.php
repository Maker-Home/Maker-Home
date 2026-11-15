{{--
    The schedule of tasks (App\Http\Controllers\Admin\Jobs\ListScheduledJobs): every built-in task and
    every task a person scheduled, each by its name in words, when it runs in words, its options where it
    has any, and its last run and last success. A task a person scheduled is taken off the schedule
    behind an "are you sure" that names it. On a phone each row is a block.
--}}
<x-layouts.admin title="Scheduled tasks">
    <x-page-header title="Scheduled tasks">
        <x-slot:actions>
            <a class="btn btn-primary" href="{{ route('admin.jobs.schedulable') }}">Schedule a task</a>
        </x-slot:actions>
    </x-page-header>
    @include('admin.jobs.tabs')
    <x-admin-notices :done="$done" :refusal="$refusal" />
    <x-card title="The schedule" id="scheduleTitle" testid="schedule" flush>
        @if ($listRefusal !== null)
            <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
        @elseif ($jobs === [])
            <x-empty testid="emptySchedule">Nothing is scheduled.</x-empty>
        @else
            <x-table label="The schedule" :headings="['Task', 'When it runs', 'Options', 'Last run', 'Last succeeded', 'Actions']" actions>
                @foreach ($jobs as $job)
                    @php($jobName = trim(view('admin.jobs.name', ['jobKey' => $job->job])->render()))
                    <tr data-testid="scheduledJob" data-job="{{ $job->job }}">
                        <td>
                            <div>{{ $jobName }}</div>
                            <div class="small text-secondary">
                                @if ($job->builtIn)
                                    Built in
                                @elseif ($job->scheduledByPersonId !== null)
                                    Scheduled by <a href="{{ route('admin.people.show', ['personId' => $job->scheduledByPersonId]) }}">an admin</a>
                                @else
                                    Scheduled by the system
                                @endif
                            </div>
                        </td>
                        <td>@include('admin.jobs.scheduleWords', ['schedule' => $job->schedule, 'runAt' => $job->runAt, 'zone' => $zone])</td>
                        <td data-minor>@include('admin.jobs.parameters', ['parameters' => $job->parameters])</td>
                        <td><x-moment :at="$job->lastRunAt" /></td>
                        <td><x-moment :at="$job->lastSuccessAt" /></td>
                        <td>
                            <div class="btn-list flex-nowrap">
                                <a class="btn btn-outline-secondary btn-sm" href="{{ route('admin.jobs.runs', $job->id === null ? ['job' => $job->job] : ['scheduledJobId' => $job->id]) }}">Runs<span class="visually-hidden"> of {{ $jobName }}</span></a>
                                @if ($job->id !== null)
                                    <x-confirm-action :id="'remove-'.$job->id" :label="'Remove'" :title="'Take '.$jobName.' off the schedule?'" confirm="Take it off" small
                                                      :action="route('admin.jobs.remove', ['scheduledJobId' => $job->id])">
                                        <p class="mb-0">It runs {{ strtolower(trim(view('admin.jobs.scheduleWords', ['schedule' => $job->schedule, 'runAt' => null, 'zone' => $zone])->render())) }} now and will not run again. Its past runs stay listed for a week.</p>
                                    </x-confirm-action>
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <div class="card-footer">
            <x-admin.pager :next="$next" :first="$first" />
        </div>
    </x-card>
</x-layouts.admin>
