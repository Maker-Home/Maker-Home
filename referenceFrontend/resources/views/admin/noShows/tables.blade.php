{{--
    A person's no-shows and blocks (EVT-21), drawn by a block's page (admin.noShows.show) and the No-shows
    card of a person's page (admin.noShows.personCard) from $blocks, the person's blocks as
    listRegistrationBlocks answers them, the newest made first. The No-shows table holds each block's
    no-show once, the class that ended last first (App\Support\Admin\NoShowWords::history()): the class,
    with a link to the admin's page of it, and its day; then Excuse, a box that asks the reason, where the
    block it calls for waits or holds, or Clear excuse behind the confirm box, where that block was
    withdrawn and counts no no-show, the one trace of an excuse a block shows. The Blocks table holds each
    block: from and until, its status, its days, who decided it and why it was declined or ended; with
    $endOnRows, End block on a block that holds, a box that asks the reason. Each form carries $from, the
    page it goes back to, and $tableId makes each box's id unique on its page. Each act is drawn disabled where the person may not decide blocks ($mayDecide).
    $zone is the organization's time zone, which a day is told in.
--}}
@use('App\ApiClient\RegistrationBlockStatus')
@use('App\Support\Admin\NoShowWords')
@php
    $history = NoShowWords::history($blocks->items);
@endphp
<h3 class="h4 mt-3 mb-2">No-shows</h3>
<x-table label="No-shows" :headings="['Class', 'Day', 'Actions']" actions>
    @foreach ($history as $row)
        @php($registration = $row['registration'])
        <tr data-testid="noShowRow">
            <td><a href="{{ route('admin.events.show', ['eventId' => $registration->eventId]) }}">{{ $registration->eventTitle }}</a></td>
            <td>{{ NoShowWords::calendarDay($registration->endsOn) }}</td>
            <td>
                @if (NoShowWords::excusable($row['block']))
                    <x-permitted-action :when="$mayDecide" label="Excuse" testid="excuseNoShow" small>
                        <x-confirm-action :id="'excuse-'.$tableId.'-'.$registration->id" testid="excuseNoShow" label="Excuse" small tone="primary" title="Excuse this no-show?" confirm="Excuse" method="put"
                                          :action="route('admin.noShows.excuse', ['eventRegistrationId' => $registration->id])">
                            <x-slot:fields>
                                @foreach ($from as $field => $value)
                                    <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                                @endforeach
                            </x-slot:fields>
                            <div class="mb-0">
                                <label class="form-label required" for="excuse-{{ $tableId }}-{{ $registration->id }}-reason">Reason</label>
                                <textarea class="form-control" id="excuse-{{ $tableId }}-{{ $registration->id }}-reason" name="reason" rows="3" required></textarea>
                            </div>
                        </x-confirm-action>
                    </x-permitted-action>
                @elseif (NoShowWords::excused($row['block']))
                    <x-permitted-action :when="$mayDecide" label="Clear excuse" testid="clearExcuse" small>
                        <x-confirm-action :id="'clearExcuse-'.$tableId.'-'.$registration->id" testid="clearExcuse" label="Clear excuse" small title="Clear the excuse?" confirm="Clear excuse" method="delete"
                                          :action="route('admin.noShows.excuse.clear', ['eventRegistrationId' => $registration->id])">
                            <x-slot:fields>
                                @foreach ($from as $field => $value)
                                    <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                                @endforeach
                            </x-slot:fields>
                            <p class="mb-0">{{ $registration->eventTitle }} counts as a no-show again.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                @endif
            </td>
        </tr>
    @endforeach
</x-table>

<h3 class="h4 mt-3 mb-2">Blocks</h3>
<x-table label="Blocks" :headings="$endOnRows ? ['From', 'Until', 'Status', 'Days', 'Decided by', 'Reason', 'Actions'] : ['From', 'Until', 'Status', 'Days', 'Decided by', 'Reason']" :actions="$endOnRows">
    @foreach ($blocks->items as $listed)
        <tr data-testid="blockHistoryRow">
            <td>{{ NoShowWords::day($listed->startsAt, $zone) }}</td>
            <td>{{ NoShowWords::day($listed->endsAt, $zone) }}</td>
            <td><span class="{{ NoShowWords::badge($listed->status) }}">{{ NoShowWords::status($listed->status) }}</span></td>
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
