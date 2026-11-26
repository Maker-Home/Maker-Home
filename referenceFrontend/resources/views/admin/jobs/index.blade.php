{{--
    The schedule of tasks (App\Http\Controllers\Admin\Jobs\ListScheduledJobs): every built-in task and
    every task a person scheduled, each by its name in words, when it runs in words (a built-in task's as
    it is declared, a scheduled task's by its schedule), its options where it has any, and its last run and last success. A task a person scheduled is taken off the schedule
    behind an "are you sure" that names it, drawn disabled, with the kit's sentence, where the person
    may not remove it. On a phone each row is a block.

    Remove acts in place (public/assets/parts.js): it carries the schedule's page and redraws the schedule
    (ListScheduledJobs::LIST). What it left is said as the notice ($done); its refusal is drawn beside the
    task's Remove ($rowRefusal, for $refusedFor), or as the notice where the task is not on this page
    ($refusal).
--}}
@use('App\Http\Controllers\Admin\Jobs\ListScheduledJobs')
<x-layouts.admin title="Scheduled tasks">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header part="tabHead" title="Scheduled tasks">
        <x-slot:actions>
            <a class="btn btn-primary" href="{{ route('admin.jobs.schedulable') }}">Schedule a task</a>
        </x-slot:actions>
    </x-page-header>
    @include('admin.jobs.tabs')

    <x-tab-panel>
        @if ($done !== null)
            <div class="alert alert-success" role="status" data-mh-notice data-testid="done">{{ $done }}</div>
        @endif
        @if ($refusal !== null)
            <x-refusal :refusal="$refusal" notice />
        @endif
        <x-card title="The schedule" id="scheduleTitle" part="{{ \App\Http\Controllers\Admin\Jobs\ListScheduledJobs::LIST }}" testid="schedule" flush>
            @if ($listRefusal !== null)
                <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
            @elseif ($jobs === [])
                <x-empty testid="emptySchedule">Nothing is scheduled.</x-empty>
            @else
                <x-table label="The schedule" :headings="['Task', 'Schedule', 'Options', 'Last run', 'Last succeeded', 'Actions']" actions>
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
                            <td>
                                @if ($job->builtIn)
                                    @include('admin.jobs.timingWords', ['timing' => $job->timing, 'zone' => $zone])
                                @else
                                    @include('admin.jobs.scheduleWords', ['schedule' => $job->schedule, 'runAt' => $job->runAt, 'zone' => $zone])
                                @endif
                            </td>
                            <td data-minor>@include('admin.jobs.parameters', ['parameters' => $job->parameters])</td>
                            <td><x-moment :at="$job->lastRunAt" /></td>
                            <td><x-moment :at="$job->lastSuccessAt" /></td>
                            <td>
                                <div class="btn-list flex-nowrap">
                                    <a class="btn btn-outline-secondary btn-sm" href="{{ route('admin.jobs.runs', $job->id === null ? ['job' => $job->job] : ['scheduledJobId' => $job->id]) }}">Runs<span class="visually-hidden"> of {{ $jobName }}</span></a>
                                    @if ($job->id !== null)
                                        <x-permitted-action operation="removeScheduledJob" label="Remove" :testid="'remove-'.$job->id" small>
                                            <x-confirm-action :id="'remove-'.$job->id" :testid="'remove-'.$job->id" :label="'Remove'" :title="'Remove '.$jobName.' from the schedule?'" confirm="Remove" small
                                                              :action="route('admin.jobs.remove', ['scheduledJobId' => $job->id])" :target="\App\Http\Controllers\Admin\Jobs\ListScheduledJobs::LIST"
                                                              :etag="$refusedFor === $job->id ? \App\Support\Admin\RecordTags::forForm(request(), null, $job->etag) : $job->etag">
                                                <x-slot:fields>@if ($cursor !== null)<input type="hidden" name="{{ ListScheduledJobs::CURSOR }}" value="{{ $cursor }}">@endif</x-slot:fields>
                                                <p class="mb-0">It runs {{ strtolower(trim(view('admin.jobs.scheduleWords', ['schedule' => $job->schedule, 'runAt' => null, 'zone' => $zone])->render())) }} now and will not run again. Its past runs stay listed for a week.</p>
                                            </x-confirm-action>
                                        </x-permitted-action>
                                    @endif
                                </div>
                            </td>
                        </tr>
                        @if ($job->id !== null && $refusedFor === $job->id && $rowRefusal !== null)
                            <tr data-testid="removeRefused">
                                <td colspan="6" data-label="Remove"><x-refusal :refusal="$rowRefusal" /></td>
                            </tr>
                        @endif
                    @endforeach
                </x-table>
            @endif
            <div class="card-footer">
                <x-admin.pager :list="$listPage" :target="\App\Http\Controllers\Admin\Jobs\ListScheduledJobs::LIST" :previous="$previous" :next="$next" :first="$first" />
            </div>
        </x-card>
    </x-tab-panel>
</x-layouts.admin>
