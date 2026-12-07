{{--
    The jobs that may be put on a schedule (App\Http\Controllers\Admin\Jobs\ListSchedulableJobs), each
    by its name in words and what it does, with Schedule or run, which opens the form in a modal over this
    page (a page of its own with script off), drawn disabled, with the kit's sentence, where the person
    may not schedule a job. What a job asks for is asked on the form. Its save schedules or
    runs a job and goes to the schedule, another page, so the link is marked a page of its own
    (data-mh-page) and names no part of this one.
--}}
<x-layouts.admin title="Schedule a job">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header part="tabHead" title="Schedule a job">Jobs you can put on a schedule or run now.</x-page-header>
    @include('admin.jobs.tabs')

    <x-tab-panel>
        <x-card title="Jobs you can schedule" id="schedulableTitle" part="schedulableList" testid="schedulableJobs" flush>
            @if ($listRefusal !== null)
                <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
            @elseif ($jobs === [])
                <x-empty testid="noSchedulableJobs">There is no job to schedule.</x-empty>
            @else
                <x-table label="Jobs you can schedule" :headings="['Job', 'What it does', 'Actions']" actions>
                    @foreach ($jobs as $job)
                        @php($jobName = trim(view('admin.jobs.name', ['jobKey' => $job->job])->render()))
                        <tr data-testid="schedulableJob" data-job="{{ $job->job }}">
                            <td>{{ $jobName }}</td>
                            <td>{{ $job->description }}</td>
                            <td>
                                <x-permitted-action operation="scheduleJob" label="Schedule or run" :testid="'schedule-'.$job->job" small>
                                    <x-button variant="primary" small :href="route('admin.jobs.schedule', ['job' => $job->job])" :of="$jobName" modal :testid="'schedule-'.($job->job)" data-mh-page>Schedule or run</x-button>
                                </x-permitted-action>
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <div class="card-footer">
                <x-admin.pager :list="$listPage" target="schedulableList" :previous="$previous" :next="$next" :first="$first" />
            </div>
        </x-card>
    </x-tab-panel>
</x-layouts.admin>
