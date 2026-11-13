{{--
    The jobs that may be put on a schedule (App\Http\Controllers\Admin\Jobs\ListSchedulableJobs), each
    with what it does and the parameters it declares, and a link to the form that schedules it.
--}}
<x-layouts.admin title="Schedule a job">
    <div class="page-header d-print-none">
        <h1 class="page-title">Schedule a job</h1>
        <p class="text-secondary mb-0">Only a job that declares itself schedulable can be put on a schedule.</p>
    </div>
    @include('admin.jobs.tabs')
    <section class="card" aria-labelledby="schedulableTitle" data-testid="schedulableJobs">
        <div class="card-header"><h2 class="card-title" id="schedulableTitle">Jobs that can be scheduled</h2></div>
        @if ($listRefusal !== null)
            <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
        @elseif ($jobs === [])
            <div class="card-body"><p class="mb-0 text-secondary">No job on this page can be scheduled.</p></div>
        @else
            <div class="table-responsive" tabindex="0" role="region" aria-label="The jobs, which scroll sideways on a narrow screen">
                <table class="table card-table table-vcenter">
                    <thead>
                        <tr>
                            <th scope="col">Job</th>
                            <th scope="col">What it does</th>
                            <th scope="col">Parameters</th>
                            <th scope="col"><span class="visually-hidden">What can be done</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($jobs as $job)
                            <tr data-testid="schedulableJob" data-job="{{ $job->job }}">
                                <td>{{ $job->job }}</td>
                                <td>{{ $job->description }}</td>
                                <td>
                                    @if ($job->parameters === [])
                                        <span class="text-secondary">None</span>
                                    @else
                                        <ul class="list-unstyled mb-0">
                                            @foreach ($job->parameters as $parameter)
                                                <li><code>{{ $parameter->name }}</code>, {{ is_string($parameter->type) ? $parameter->type : $parameter->type->value }}{{ $parameter->required ? ', required' : '' }}</li>
                                            @endforeach
                                        </ul>
                                    @endif
                                </td>
                                <td><a class="btn btn-primary btn-sm" href="{{ route('admin.jobs.schedule', ['job' => $job->job]) }}">Schedule or run<span class="visually-hidden"> {{ $job->job }}</span></a></td>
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
