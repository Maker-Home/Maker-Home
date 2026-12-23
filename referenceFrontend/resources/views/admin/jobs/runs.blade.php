{{--
    The runs of scheduled jobs, a page of runs under the list's bar (ADM-1). $runs is a page of the API's list,
    or null where the API refused, with $listRefusal then; $cursor the page's cursor; $bar the list's bar; $kept
    the address's filters, for the pager. The scheduled job the schedule's Runs sets has no pill: a line, a part
    of its own, says the list shows its runs alone, with Show all runs, which drops that filter alone and
    redraws the line, the bar and the results in place. Each run is shown by its job's name in words, its status
    as the bar's choices are, and when it started and ended.
--}}
@use('App\Enums\Tone')
@use('App\Support\Admin\JobWords')
@php
    $rows = $runs !== null ? $runs->items : [];
@endphp
<x-layouts.admin title="Job runs">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header part="tabHead" title="Job runs">Runs are kept for a week.</x-page-header>
    @include('admin.jobs.tabs')

    <x-tab-panel>
        <div id="{{ \App\Support\Admin\Lists\ListBar::ELSEWHERE }}" data-mh-part>
            @foreach ($bar->setElsewhere as $scheduled)
                <p class="mb-3" data-testid="oneScheduledJob">The runs of one scheduled job. <a href="{{ $scheduled->clear }}" data-mh-target="listElsewhere listBar listResults">Show all runs</a></p>
            @endforeach
        </div>
        <x-list-bar :bar="$bar" label="Job runs" class="mb-3" />
        <x-list-bar.results>
            <x-card title="Runs" id="runsTitle" testid="runs" flush>
                @if ($listRefusal !== null)
                    <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
                @elseif ($rows === [])
                    <x-empty testid="noRuns">No runs found.</x-empty>
                @else
                    <x-table label="The runs" :headings="['Job', 'Status', 'Started', 'Ended']">
                        @foreach ($rows as $run)
                            @php($runStatus = is_string($run->state) ? $run->state : $run->state->value)
                            <tr data-testid="run">
                                <td>@include('admin.jobs.name', ['jobKey' => $run->job])</td>
                                <td><x-status :tone="match ($runStatus) { 'succeeded' => Tone::Success, 'failed' => Tone::Danger, 'running' => Tone::Info, default => Tone::Neutral }">{{ JobWords::runState($run->state) }}</x-status></td>
                                <td><x-moment :at="$run->startedAt" /></td>
                                <td><x-moment :at="$run->endedAt" /></td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-pager :list="$runs" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.jobs.runs', $kept) : null"
                               :previous="$runs !== null && $runs->previousCursor !== null ? route('admin.jobs.runs', [...$kept, 'cursor' => $runs->previousCursor]) : null"
                               :next="$runs !== null && $runs->nextCursor !== null ? route('admin.jobs.runs', [...$kept, 'cursor' => $runs->nextCursor]) : null" label="Pages of the runs" />
            </x-card>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
