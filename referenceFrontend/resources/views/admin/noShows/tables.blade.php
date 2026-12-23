{{--
    A person's no-shows and blocks as two tables, drawn by a block's page and the No-shows card of a person's
    page, with Excuse or Clear excuse on each no-show and End block on a block that holds (EVT-21, EVT-22).
    $noShows is a page of the person's no-shows, newest class first, with the pager where there are more, or its
    refusal; $blocks the person's blocks, newest made first, or its refusal; $current the block whose page this
    is, whose row reads "This block" and is not linked; $endOnRows whether End block is offered on a block that
    holds; $from the page each form goes back to; $tableId what makes each box's id unique on its page; $zone
    the organization's time zone, which a day is told in; $pagedParts the page's other parts the no-shows' pager
    redraws, keeping the query fields $pagerFilters names and no other; $headExcuse the registration of a
    no-show whose Excuse is the page's own main act, whose refusal the page draws under its head and the history
    does not. A no-show says its class, its day, whether it counts, with its step, and what became of it:
    excused, by whom, when and why; the block it called for, linked to its page; or a warning; a no-show with an
    appeal that waits reads "Appealed" first, linked to the appeal, which every reader of these tables may read.
    Each row's forms carry the row's own version tag, and End block the block's; each act is drawn disabled
    where the person may not make its call; and both tables are one part of the page, noShowHistory, with the
    refusal of a row's form at its top, which each row's press and the pager redraw in place.
--}}
@use('App\ApiClient\RegistrationBlockStatus')
@use('App\Http\Controllers\Admin\NoShows\NoShowHistory')
@use('App\Support\Admin\NoShowWords')
@use('App\Support\Api\ShownRefusal')
<div id="noShowHistory" data-mh-part>
    @php
        $excuseForms = isset($headExcuse) ? 'excuseNoShow-(?!'.preg_quote($headExcuse, '/').'$)' : 'excuseNoShow-';
    @endphp
    @include('admin.noShows.refused', ['forms' => $endOnRows ? $excuseForms.'|clearNoShowExcuse-|endBlock-' : $excuseForms.'|clearNoShowExcuse-'])
    <h3 class="h4 mt-3 mb-2">No-shows</h3>
    @if ($noShows instanceof ShownRefusal)
        <x-refusal :refusal="$noShows" />
    @elseif ($noShows->items === [])
        <x-empty testid="noNoShowRows">No no-shows</x-empty>
    @else
        <x-table label="No-shows" :headings="['Class', 'Day', 'Counts', 'What became of it', 'Actions']" actions>
            @foreach ($noShows->items as $row)
                @php
                    $registration = $row->registration;
                    $isCurrent = $row->block !== null && $row->block->id === $current;
                    $excused = NoShowWords::excused($row);
                @endphp
                <tr data-testid="noShowRow" @if ($isCurrent) class="table-active" aria-current="true" @endif>
                    <td>
                        <a href="{{ route('admin.sessions.show', ['sessionId' => $registration->session->id]) }}">{{ $registration->session->name }}</a>
                        @if ($isCurrent)
                            <span class="badge bg-primary-lt ms-1" data-testid="thisBlock">This block</span>
                        @endif
                    </td>
                    <td>{{ NoShowWords::calendarDay($registration->endsOn) }}</td>
                    <td data-testid="noShowCounts">{{ NoShowWords::counts($row->noShow) }}</td>
                    <td data-testid="noShowOutcome">
                        @if (NoShowWords::appealWaits($row->noShow))
                            <div><a href="{{ route('admin.noShows.appeal', ['noShowAppealId' => $row->noShow->appeal->id]) }}" data-testid="noShowAppealed">Appealed</a></div>
                        @endif
                        @if ($excused)
                            <div>Excused</div>
                            @if ($row->noShowExcuse?->excusedBy !== null)
                                <div class="text-secondary small">By {{ $row->noShowExcuse->excusedBy->name }}@if ($row->noShow->excusedAt !== null) on {{ NoShowWords::day($row->noShow->excusedAt, $zone) }}@endif</div>
                            @elseif ($row->noShow->excusedAt !== null)
                                <div class="text-secondary small">On {{ NoShowWords::day($row->noShow->excusedAt, $zone) }}</div>
                            @endif
                            @if ($row->noShowExcuse !== null)
                                <div class="text-secondary small">{{ $row->noShowExcuse->reason }}</div>
                            @endif
                        @elseif ($row->block !== null)
                            @if ($isCurrent)
                                {{ NoShowWords::status($row->block->status) }}
                            @else
                                <a href="{{ route('admin.noShows.show', ['registrationBlockId' => $row->block->id]) }}" data-testid="noShowBlock">{{ NoShowWords::status($row->block->status) }}</a>
                            @endif
                        @elseif ($row->noShow->acknowledgedAt !== null)
                            <div>Warning acknowledged</div>
                            <div class="text-secondary small">{{ NoShowWords::day($row->noShow->acknowledgedAt, $zone) }}</div>
                        @else
                            Warning
                        @endif
                    </td>
                    <td>
                        @if (! $excused)
                            <x-permitted-action operation="excuseNoShow" label="Excuse" testid="excuseNoShow" small>
                                <x-confirm-action :id="'excuse-'.$tableId.'-'.$registration->id" testid="excuseNoShow" label="Excuse" small tone="primary" title="Excuse this no-show?" confirm="Excuse" method="put"
                                                  :action="route('admin.noShows.excuse', ['registrationId' => $registration->id])"
                                                  :target="\App\Http\Controllers\Admin\NoShows\NoShowHistory::PART"
                                                  :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\NoShows\NoShowForms::excuse($registration->id), $row->etag)">
                                    <x-slot:fields>
                                        @foreach ($from as $field => $value)
                                            <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                                        @endforeach
                                    </x-slot:fields>
                                    <x-field field="reason" :id="'excuse-'.$tableId.'-'.$registration->id.'-reason'" label="Reason" type="textarea" required />
                                </x-confirm-action>
                            </x-permitted-action>
                        @else
                            <x-permitted-action operation="clearNoShowExcuse" label="Clear excuse" testid="clearExcuse" small>
                                <x-confirm-action :id="'clearExcuse-'.$tableId.'-'.$registration->id" testid="clearExcuse" label="Clear excuse" small title="Clear the excuse?" confirm="Clear excuse" method="delete"
                                                  :action="route('admin.noShows.excuse.clear', ['registrationId' => $registration->id])"
                                                  :target="\App\Http\Controllers\Admin\NoShows\NoShowHistory::PART"
                                                  :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\NoShows\NoShowForms::clearExcuse($registration->id), $row->etag)">
                                    <x-slot:fields>
                                        @foreach ($from as $field => $value)
                                            <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                                        @endforeach
                                    </x-slot:fields>
                                    <p class="mb-0">{{ $registration->session->name }} counts as a no-show again.</p>
                                </x-confirm-action>
                            </x-permitted-action>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-table>
        <x-pager :target="$pagedParts ?? \App\Http\Controllers\Admin\NoShows\NoShowHistory::PART" :list="$noShows" :cursor="$noShows->nextCursor" :name="NoShowHistory::CURSOR" :filters="$pagerFilters ?? []" label="Pages of the no-shows" />
    @endif

    <h3 class="h4 mt-3 mb-2">Blocks</h3>
    @if ($blocks instanceof ShownRefusal)
        <x-refusal :refusal="$blocks" />
    @elseif ($blocks->items === [])
        <x-empty testid="noBlockRows">No blocks</x-empty>
    @else
        <x-table label="Blocks" :headings="$endOnRows ? ['From', 'Until', 'Status', 'Days', 'Decided by', 'Reason', 'Actions'] : ['From', 'Until', 'Status', 'Days', 'Decided by', 'Reason']" :actions="$endOnRows">
            @foreach ($blocks->items as $listed)
                <tr data-testid="blockHistoryRow">
                    <td>{{ NoShowWords::day($listed->startsAt, $zone) }}</td>
                    <td>{{ NoShowWords::day($listed->endsAt, $zone) }}</td>
                    <td><x-status :tone="NoShowWords::tone($listed->status)">{{ NoShowWords::status($listed->status) }}</x-status></td>
                    <td>{{ $listed->days ?? '—' }}</td>
                    <td>{{ $listed->decidedBy?->name ?? '—' }}</td>
                    <td>{{ NoShowWords::reason($listed) }}</td>
                    @if ($endOnRows)
                        <td>
                            @if ($listed->status === RegistrationBlockStatus::Active)
                                @include('admin.noShows.endBlock', ['ended' => $listed, 'id' => 'endBlock-'.$tableId.'-'.$listed->id, 'small' => true])
                            @endif
                        </td>
                    @endif
                </tr>
            @endforeach
        </x-table>
    @endif
</div>
