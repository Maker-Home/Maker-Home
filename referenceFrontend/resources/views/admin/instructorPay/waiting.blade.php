{{--
    The Waiting tab of the treasurer's page of instructor pay
    (App\Http\Controllers\Admin\InstructorPay\ShowWaitingEarnings, INS-4, INS-5): the lines that wait for
    approval ($listed, paged by the API's cursor), grouped under each class ($groups, the oldest line
    first), the class's title leading to its admin page. Each row is its own anchor (`earning-` and its
    id), so a queue's item leads to it: the instructor, leading to their admin page; what the line was
    worked from; its amount with its sign, with the badge Question while its instructor's question waits
    for an answer (INS-7); and its type, a correction naming the line it corrects where
    $read holds it (EarningWords). Approve sends the row's line at once; Change amount opens its form in a
    modal (admin.instructorPay.changeAmount), carrying the page of the list shown ($cursor) so its Save
    comes back to it. Both are drawn disabled, with the kit's sentence, for
    a person who may not manage instructor pay ($mayManage). The list is the part #waitingList, which both
    presses and the pager redraw in place. A refusal of Approve is drawn in its row, or at the top of the
    list where its row is no longer on it.
--}}
@use('App\Http\Controllers\Admin\InstructorPay\EarningWords')
@php
    $refusedRow = $faults->form !== null && str_starts_with($faults->form, 'approveEarning-') ? substr($faults->form, strlen('approveEarning-')) : null;
@endphp
<x-layouts.admin :title="\App\Http\Controllers\Admin\InstructorPay\InstructorPayTabs::TITLE">
    @include('admin.instructorPay.head')

    <x-tab-panel>
        @include('admin.shared.done')
        <x-card title="Waiting" id="waitingTitle" part="waitingList" flush testid="waiting">
            @if ($refusedRow !== null && ! isset($read[$refusedRow]) && $faults->refusal !== null)
                <div class="card-body pb-0" data-testid="rowRefused"><x-refusal :refusal="$faults->refusal" /></div>
            @endif
            @if ($groups === [])
                <x-empty icon="inbox" testid="nothingWaits">Nothing waits for approval.</x-empty>
            @else
                @foreach ($groups as $group)
                    <section class="card-body border-bottom" aria-labelledby="class-{{ $group['event']->id }}" data-testid="waitingClass">
                        <h3 class="card-title mb-2" id="class-{{ $group['event']->id }}"><a href="{{ route('admin.events.show', ['eventId' => $group['event']->id]) }}" data-testid="waitingClassLink">{{ $group['event']->title }}</a></h3>
                        <x-table :label="'Pay waiting for '.$group['event']->title" :headings="['Instructor', 'Worked from', 'Amount', 'Type', 'Actions']" actions>
                            @foreach ($group['lines'] as $line)
                                <tr id="earning-{{ $line->id }}" data-testid="waitingRow">
                                    <td><a href="{{ route('admin.people.show', ['personId' => $line->instructor->id]) }}" data-testid="instructor">{{ $line->instructor->name }}</a></td>
                                    <td data-testid="workedFrom">{{ EarningWords::workedFrom($line) }}</td>
                                    <td data-testid="earningAmount">{{ EarningWords::amount($line) }}@if (EarningWords::questionOpen($line->question)) <span class="badge bg-warning-lt ms-1" data-testid="questionBadge">Question</span>@endif</td>
                                    <td data-testid="earningType">{{ EarningWords::type($line, $read) }}</td>
                                    <td>
                                        <div class="btn-list flex-nowrap">
                                            <x-permitted-action :when="$mayManage" label="Approve" testid="approve" small>
                                                <form method="post" action="{{ route('admin.instructorPay.approve', ['instructorEarningId' => $line->id]) }}" class="d-inline" data-mh-target="waitingList">
                                                    @csrf
                                                    @method('PUT')
                                                    <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\InstructorPay\ApproveEarning::form($line->id), $line->etag)" />
                                                    <button type="submit" class="btn btn-sm btn-primary" data-testid="approve">Approve<span class="visually-hidden"> {{ $line->instructor->name }}'s pay</span></button>
                                                </form>
                                            </x-permitted-action>
                                            <x-permitted-action :when="$mayManage" label="Change amount" testid="changeAmount" small>
                                                <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.instructorPay.amount', array_filter(['eventId' => $line->event->id, 'instructorEarningId' => $line->id, 'cursor' => $cursor])) }}" data-mh-modal data-mh-target="waitingList" data-testid="changeAmount">Change amount<span class="visually-hidden"> of {{ $line->instructor->name }}'s pay</span></a>
                                            </x-permitted-action>
                                        </div>
                                        @if ($refusedRow === $line->id && $faults->refusal !== null)
                                            <div class="mt-2" data-testid="rowRefused"><x-refusal :refusal="$faults->refusal" /></div>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </x-table>
                    </section>
                @endforeach
            @endif
            <x-admin.pager target="waitingList" :cursor="$listed->nextCursor" :filters="[]" label="Pages of the pay waiting" footer />
        </x-card>
    </x-tab-panel>
</x-layouts.admin>
