{{--
    The schedule (App\Http\Controllers\Admin\Jobs\ListScheduledJobs): every built-in job and every job a
    person scheduled, with its last run and last success. A job a person scheduled is removed after a
    confirm that names it.
--}}
<x-layouts.admin title="Jobs">
    <div class="page-header d-print-none">
        <h1 class="page-title">Jobs</h1>
        <p class="text-secondary mb-0">What runs on a schedule, and when it last ran.</p>
    </div>
    @include('admin.jobs.tabs')
    <x-admin-notices :done="$done" :refusal="$refusal" />
    <section class="card" aria-labelledby="scheduleTitle" data-testid="schedule">
        <div class="card-header"><h2 class="card-title" id="scheduleTitle">The schedule</h2></div>
        @if ($listRefusal !== null)
            <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
        @elseif ($jobs === [])
            <div class="card-body"><p class="mb-0 text-secondary">Nothing is on the schedule on this page.</p></div>
        @else
            <div class="table-responsive" tabindex="0" role="region" aria-label="The schedule, which scrolls sideways on a narrow screen">
                <table class="table card-table table-vcenter">
                    <thead>
                        <tr>
                            <th scope="col">Job</th>
                            <th scope="col">Schedule</th>
                            <th scope="col">Parameters</th>
                            <th scope="col">Last run</th>
                            <th scope="col">Last success</th>
                            <th scope="col"><span class="visually-hidden">What can be done</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($jobs as $job)
                            <tr data-testid="scheduledJob" data-job="{{ $job->job }}">
                                <td>
                                    <div>{{ $job->job }}</div>
                                    <div class="text-secondary small">
                                        @if ($job->builtIn)
                                            Built in
                                        @else
                                            Scheduled by {{ $job->scheduledByPersonId ?? 'the system' }}
                                        @endif
                                    </div>
                                </td>
                                <td>
                                    {{ is_string($job->schedule) ? $job->schedule : $job->schedule->value }}
                                    @if ($job->runAt !== null)
                                        <div class="small"><x-moment :at="$job->runAt" :zone="$zone" /></div>
                                    @endif
                                </td>
                                <td>@include('admin.jobs.parameters', ['parameters' => $job->parameters])</td>
                                <td><x-moment :at="$job->lastRunAt" :zone="$zone" /></td>
                                <td><x-moment :at="$job->lastSuccessAt" :zone="$zone" /></td>
                                <td>
                                    <div class="btn-list flex-nowrap">
                                        <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.jobs.runs', $job->id === null ? ['job' => $job->job] : ['scheduledJobId' => $job->id]) }}">Runs<span class="visually-hidden"> of {{ $job->job }}</span></a>
                                        @if ($job->id !== null)
                                            <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#remove-{{ $job->id }}">Remove<span class="visually-hidden"> {{ $job->job }}</span></button>
                                        @endif
                                    </div>
                                </td>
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

    @foreach ($jobs as $job)
        @if ($job->id !== null)
            <div class="modal modal-blur fade" id="remove-{{ $job->id }}" tabindex="-1" aria-labelledby="remove-{{ $job->id }}-title" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered" role="document">
                    <form class="modal-content" method="post" action="{{ route('admin.jobs.remove', ['scheduledJobId' => $job->id]) }}">
                        @csrf
                        <div class="modal-header">
                            <h2 class="modal-title h3" id="remove-{{ $job->id }}-title">Take {{ $job->job }} off the schedule?</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            It runs {{ is_string($job->schedule) ? $job->schedule : $job->schedule->value }} now and will not run again. Its past runs stay listed until they are purged.
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Keep it</button>
                            <button type="submit" class="btn btn-danger">Remove</button>
                        </div>
                    </form>
                </div>
            </div>
        @endif
    @endforeach
</x-layouts.admin>
