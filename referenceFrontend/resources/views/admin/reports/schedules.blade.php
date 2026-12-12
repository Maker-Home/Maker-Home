{{--
    The reports sent on a schedule (App\Http\Controllers\Admin\Reports\ListReportSchedules, REP-5), the
    oldest first, paged by the API's cursor. Each row names its report from $reports, its saved view from
    the person's own views ($views), how often, the role ($roles) or the chat channel at its transport
    ($transports) it goes to, who made it ($me is the person signed in; another maker links to their page
    where $makerLinks gives one; a maker no longer on file is said so), and its status: Active, or not sending because its maker can no longer send it. What a list could
    not be read for is named as the page cannot name it. New schedule leads to a new schedule's page, and
    is drawn disabled for a person who may not call createReportSchedule. Delete asks first, and redraws
    the list in place, with its refusal inside it.
--}}
@use('App\Http\Controllers\Admin\Reports\ReportWords')
@use('App\Support\Api\ShownRefusal')
@use('App\Support\Admin\Words')
@php
    $reportName = static fn (string $key): string => is_array($reports) && isset($reports[$key]) ? $reports[$key]->name : Words::of($key);
    $viewName = static fn (?string $id): string => $id === null ? 'None' : (is_array($views) && isset($views[$id]) ? $views[$id]->name : 'A view of the person who made it');
    $sentTo = static function (\App\ApiClient\ReportSchedule $schedule) use ($roles, $transports): string {
        if ($schedule->destination !== null) {
            $transport = is_array($transports) && isset($transports[$schedule->destination->pluginId]) ? $transports[$schedule->destination->pluginId]->name : 'Chat';

            return $transport.': '.$schedule->destination->destination;
        }
        if ($schedule->roleId !== null && is_array($roles) && isset($roles[$schedule->roleId])) {
            return 'Role: '.$roles[$schedule->roleId]->name;
        }

        return 'A role';
    };
@endphp
<x-layouts.admin :title="\App\Http\Controllers\Admin\Reports\ListReportSchedules::TITLE">
    <x-page-header :title="\App\Http\Controllers\Admin\Reports\ListReportSchedules::TITLE" :back="route('admin.reports.index')" back-label="Reports">
        Reports sent daily, weekly or monthly to the people who hold a role, or posted to a chat channel. A schedule sends only while the admin who made it can still send it.
        <x-slot:actions>
            <x-button variant="primary" :href="route('admin.reports.schedules.create')" testid="newSchedule" operation="createReportSchedule">New schedule</x-button>
        </x-slot:actions>
    </x-page-header>
    <section id="schedulesList" data-mh-part class="card" aria-labelledby="schedulesTitle">
        <div class="card-header"><h2 class="card-title" id="schedulesTitle">Every schedule</h2></div>
        @if ($faults->refusalFor(\App\Http\Controllers\Admin\Reports\RemoveReportSchedule::FORM) !== null)
            <div class="card-body pb-0">@include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Reports\RemoveReportSchedule::FORM])</div>
        @endif
        @if ($schedules === [])
            <div class="card-body">
                <x-empty testid="noSchedules">
                    No report is sent on a schedule yet.
                    <x-slot:action><x-button :href="route('admin.reports.schedules.create')" testid="newScheduleEmpty" operation="createReportSchedule">New schedule</x-button></x-slot:action>
                </x-empty>
            </div>
        @else
            <x-table label="The report schedules" :headings="['Report', 'Saved view', 'Frequency', 'Send to', 'Made by', 'Status', 'Actions']" actions data-testid="schedules">
                @foreach ($schedules as $schedule)
                    <tr data-testid="schedule">
                        <td>{{ $reportName($schedule->reportKey) }}</td>
                        <td>{{ $viewName($schedule->savedViewId) }}</td>
                        <td>{{ ReportWords::frequency($schedule->frequency) }}</td>
                        <td>{{ $sentTo($schedule) }}</td>
                        <td>
                            @if ($schedule->madeBy === null)
                                No longer on file
                            @elseif ($schedule->madeBy === $me)
                                You
                            @elseif ($makerLinks[$schedule->id] !== null)
                                <a href="{{ $makerLinks[$schedule->id] }}">Another admin</a>
                            @else
                                Another admin
                            @endif
                        </td>
                        <td>
                            @if ($schedule->outlivedMaker)
                                <x-status tone="warning" data-testid="notSending">Not sending: its maker can no longer send it</x-status>
                            @else
                                <x-status tone="success">Active</x-status>
                            @endif
                        </td>
                        <td>
                            <x-confirm-action :id="'removeSchedule'.$loop->index" testid="removeSchedule" label="Delete" title="Delete this schedule?" confirm="Delete" method="delete" small target="schedulesList"
                                              :action="route('admin.reports.schedules.remove', ['reportScheduleId' => $schedule->id])"
                                              :etag="old(\App\Http\Controllers\Admin\Reports\RemoveReportSchedule::SCHEDULE) === $schedule->id ? \App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Reports\RemoveReportSchedule::FORM, $schedule->etag) : $schedule->etag">
                                <x-slot:fields><input type="hidden" name="{{ \App\Http\Controllers\Admin\Reports\RemoveReportSchedule::SCHEDULE }}" value="{{ $schedule->id }}"></x-slot:fields>
                                <p class="mb-0">{{ $reportName($schedule->reportKey) }} stops being sent. Nothing more is sent to {{ $sentTo($schedule) }}.</p>
                            </x-confirm-action>
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        @foreach (['reports' => $reports, 'views' => $views, 'roles' => $roles, 'transports' => $transports] as $unread)
            @if ($unread instanceof ShownRefusal)
                <div class="card-body"><x-refusal :refusal="$unread" /></div>
            @endif
        @endforeach
        <x-pager :list="$listPage" target="schedulesList" footer :first="$first" :previous="$previous" :next="$next" label="Pages of the schedules" />
    </section>
</x-layouts.admin>
