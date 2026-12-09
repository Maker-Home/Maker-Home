{{--
    The Waiting tab of the treasurer's page of instructor pay
    (App\Http\Controllers\Admin\InstructorPay\ShowWaitingEarnings, INS-4, INS-5): the lines that wait for
    approval ($listed, paged by the API's cursor), grouped under each class ($groups, the oldest line
    first), the class's title leading to its admin page. Each row is its own anchor (`earning-` and its
    id), so a task leads to it: the instructor, leading to their admin page; what the line was
    worked from; its amount with its sign; and its type, a correction naming the line it corrects where
    $read holds it (EarningWords). Approve sends the row's line at once; Edit amount opens its form in a
    modal (admin.instructorPay.changeAmount), carrying the page of the list shown ($cursor) so its Save
    comes back to it. Both are drawn disabled, with the kit's sentence, for
    a person who may not make the call each makes. Over the list stands the list's bar (<x-list-bar>, $bar),
    drawn from what the list declares (App\Http\Controllers\Admin\InstructorPay\WaitingList): Instructor and
    Class, sent by its Apply, then Clear all, which with the pager redraw the bar and the list in place. The
    list is the part #waitingList, which both presses redraw in place. A refusal of Approve is drawn in its row, or at the top of the
    list where its row is no longer on it.

    Under it, the card Reimbursements waiting ($requests, PAY-76, PAY-78, the part #reimbursementsWaiting, which the
    bar's Apply and Clear all redraw with the list): the requests that wait and name a class, each the one request
    the page Reimbursements shows too, a row and its own anchor (`reimbursementRequest-` and its id): Instructor,
    Class, Amount, What for, Way, the receipt, each picture small and opening whole in a new tab, Asked (the day it
    was made), and Approve and Decline, each opening the one form of that answer in a modal
    (admin.reimbursements.approve, decline), marked as opened from here so it comes back here, and drawn disabled
    for a person who may not make the call.
--}}
@use('App\Http\Controllers\Admin\InstructorPay\EarningWords')
@use('App\Http\Controllers\Admin\Reimbursements\ReimbursementsTabs')
@use('App\Support\InstructorPay\ReimbursementWords')
@php
    $refusedRow = $faults->form !== null && str_starts_with($faults->form, 'approveEarning-') ? substr($faults->form, strlen('approveEarning-')) : null;
@endphp
<x-layouts.admin :title="\App\Http\Controllers\Admin\InstructorPay\InstructorPayTabs::TITLE">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.instructorPay.head')

    <x-tab-panel>
        <x-list-bar :bar="$bar" label="Waiting" class="mb-3" />
        <x-list-bar.results>
            <x-card title="Waiting" id="waitingTitle" part="waitingList" flush testid="waiting">
                @if ($refusedRow !== null && ! isset($read[$refusedRow]) && $faults->refusal !== null)
                    <div class="card-body pb-0" data-testid="rowRefused"><x-refusal :refusal="$faults->refusal" /></div>
                @endif
                @if ($groups === [])
                    <x-empty icon="inbox" testid="nothingWaits">{{ $filtered ? 'Nothing in this list waits for approval.' : 'Nothing waits for approval.' }}</x-empty>
                @else
                    @foreach ($groups as $group)
                        <section class="card-body border-bottom" aria-labelledby="class-{{ $group['event']->id }}" data-testid="waitingClass">
                            <h3 class="card-title mb-2" id="class-{{ $group['event']->id }}"><a href="{{ route('admin.events.show', ['eventId' => $group['event']->id]) }}" data-testid="waitingClassLink">{{ $group['event']->name }}</a></h3>
                            <x-table :label="'Pay waiting for '.$group['event']->name" :headings="['Instructor', 'Worked from', 'Amount', 'Type', 'Actions']" actions>
                                @foreach ($group['lines'] as $line)
                                    <tr id="earning-{{ $line->id }}" data-testid="waitingRow">
                                        <td><x-person-link :person="$line->instructor" data-testid="instructor" /></td>
                                        <td data-testid="workedFrom">{{ EarningWords::workedFrom($line) }}</td>
                                        <td data-testid="earningAmount">{{ EarningWords::amount($line) }}</td>
                                        <td data-testid="earningType">{{ EarningWords::type($line, $read) }}</td>
                                        <td>
                                            <div class="btn-list flex-nowrap">
                                                <x-permitted-action operation="approveInstructorEarning" label="Approve" testid="approve" small>
                                                    <form method="post" action="{{ route('admin.instructorPay.approve', ['instructorEarningId' => $line->id]) }}" class="d-inline" data-mh-target="waitingList">
                                                        @csrf
                                                        @method('PUT')
                                                        <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\InstructorPay\ApproveEarning::form($line->id), $line->etag)" />
                                                        <x-button variant="primary" small :of="($line->instructor->name).'\'s pay'" testid="approve">Approve</x-button>
                                                    </form>
                                                </x-permitted-action>
                                                <x-permitted-action operation="correctInstructorEarning" label="Edit amount" testid="changeAmount" small>
                                                    <x-button small :href="route('admin.instructorPay.amount', array_filter(['eventId' => $line->event->id, 'instructorEarningId' => $line->id, 'cursor' => $cursor]))" :of="'of '.($line->instructor->name).'\'s pay'" modal target="waitingList" testid="changeAmount">Edit amount</x-button>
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
                <x-admin.pager :target="\App\Support\Admin\Lists\ListBar::TARGET" :list="$listed" :cursor="$listed->nextCursor" :filters="array_keys($kept)" label="Pages of the pay waiting" footer />
            </x-card>
            <x-card title="Reimbursements waiting" id="reimbursementsWaitingTitle" part="reimbursementsWaiting" flush testid="reimbursementsWaiting" class="mt-3">
                @if ($requestsRefused !== null)
                    <div class="card-body"><x-refusal :refusal="$requestsRefused" /></div>
                @elseif ($requests === null || $requests->items === [])
                    <x-empty icon="inbox" testid="noReimbursementsWait">{{ $filtered ? 'No reimbursement request in this list waits.' : 'No reimbursement request waits.' }}</x-empty>
                @else
                    <x-table label="Reimbursement requests waiting" :headings="['Instructor', 'Class', 'Amount', 'What for', 'Way', 'Receipt', 'Asked', 'Actions']" actions>
                        @foreach ($requests->items as $asked)
                            <tr id="reimbursementRequest-{{ $asked->id }}" data-testid="reimbursementRow">
                                <td><x-person-link :person="$asked->person" data-testid="reimbursementInstructor" /></td>
                                <td>@if ($asked->event !== null)<a href="{{ route('admin.events.show', ['eventId' => $asked->event->id]) }}">{{ $asked->event->name }}</a>@endif</td>
                                <td data-testid="reimbursementAmount">{{ ReimbursementWords::amount($asked) }}</td>
                                <td>{{ $asked->description }}</td>
                                <td data-testid="reimbursementMethod">{{ ReimbursementWords::method($asked) }}</td>
                                <td>
                                    <div class="d-flex gap-1">
                                        @foreach ($asked->receipts as $receipt)
                                            <x-picture :picture="$receipt" opens size="thumb" :alt="'Receipt of '.$asked->person->name.', page '.($loop->index + 1)" lazy testid="reimbursementReceipt" />
                                        @endforeach
                                    </div>
                                </td>
                                <td><x-moment :at="$asked->createdAt" day /></td>
                                <td>
                                    <div class="btn-list flex-nowrap">
                                        <x-permitted-action operation="approveReimbursementRequest" label="Approve" testid="approveReimbursement" small>
                                            <x-button variant="primary" small :href="route('admin.reimbursements.approveForm', ['reimbursementRequestId' => $asked->id, ReimbursementsTabs::FROM => ReimbursementsTabs::FROM_INSTRUCTOR_PAY])" :of="($asked->person->name).'\'s reimbursement'" modal target="reimbursementsWaiting" testid="approveReimbursement">Approve</x-button>
                                        </x-permitted-action>
                                        <x-permitted-action operation="declineReimbursementRequest" label="Decline" testid="declineReimbursement" small>
                                            <x-button small :href="route('admin.reimbursements.declineForm', ['reimbursementRequestId' => $asked->id, ReimbursementsTabs::FROM => ReimbursementsTabs::FROM_INSTRUCTOR_PAY])" :of="($asked->person->name).'\'s reimbursement'" modal target="reimbursementsWaiting" testid="declineReimbursement">Decline</x-button>
                                        </x-permitted-action>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
            </x-card>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
