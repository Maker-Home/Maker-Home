{{--
    The catalogue of reports (App\Http\Controllers\Admin\Reports\ListReports, REP-4): the reports the
    person may run, under the area of each one's permission ($areas, each a heading and its reports), each
    by its name, a link to its page, and what it shows. Schedules leads to the list of schedules, drawn
    disabled for a person who may not list them (listReportSchedules).
--}}
<x-layouts.admin :title="\App\Http\Controllers\Admin\Reports\ListReports::TITLE">
    <x-page-header :title="\App\Http\Controllers\Admin\Reports\ListReports::TITLE">
        Run a report for today or for a past day, save the filters you use as a view, and have it sent on a schedule. Each report says how every number it shows is counted.
        <x-slot:actions>
            <x-permitted-action operation="listReportSchedules" label="Schedules" testid="schedulesLink">
                <a class="btn btn-outline-primary" href="{{ route('admin.reports.schedules.index') }}" data-testid="schedulesLink">Schedules</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    @forelse ($areas as $area)
        <section class="card mb-3" aria-labelledby="reportsArea{{ $loop->index }}" data-testid="reportArea">
            <div class="card-header"><h2 class="card-title" id="reportsArea{{ $loop->index }}">{{ $area['heading'] }}</h2></div>
            <x-table :label="$area['heading'].' reports'" :headings="['Name', 'Description']">
                @foreach ($area['reports'] as $report)
                    <tr data-testid="report">
                        <td><a href="{{ route('admin.reports.show', ['reportKey' => $report->key]) }}">{{ $report->name }}</a></td>
                        <td>{{ $report->description }}</td>
                    </tr>
                @endforeach
            </x-table>
        </section>
    @empty
        <section class="card" aria-label="Reports">
            <div class="card-body">
                <x-empty testid="noReports">No report is open to you. Each report needs the permission of what it shows.</x-empty>
            </div>
        </section>
    @endforelse
</x-layouts.admin>
