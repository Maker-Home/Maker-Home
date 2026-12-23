{{--
    The Waiting tab of the treasurer's page of instructor pay: the lines that wait for approval, grouped under
    each class, with Approve and Edit amount on each row, and under them the card Reimbursements waiting (INS-4,
    INS-5, PAY-76, PAY-78). $listed is the page of lines, paged by the API's cursor, $groups the lines under
    each class, oldest first, $read the lines a correction may name, $cursor the page shown, which Edit amount's
    form carries so its Save comes back to it, $bar the list's bar, whose Apply and Clear all redraw the bar,
    the list and the card in place, and $requests the reimbursement requests that wait and name a class, each
    the one request the page Reimbursements shows too. Each row and each request is its own anchor, so a task
    leads to it. Approve sends the row's line at once, its refusal drawn in its row or at the top of the list
    where the row has left it; Edit amount, Approve and Decline on a request open their form in a modal marked
    as opened from here; and each press is drawn disabled with the kit's sentence for a person who may not make
    its call. The list is the part #waitingList and the card the part #reimbursementsWaiting.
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
                        <section class="card-body border-bottom" aria-labelledby="class-{{ $group['session']->id }}" data-testid="waitingClass">
                            <h3 class="card-title mb-2" id="class-{{ $group['session']->id }}"><a href="{{ route('admin.sessions.show', ['sessionId' => $group['session']->id]) }}" data-testid="waitingClassLink">{{ $group['session']->name }}</a></h3>
                            <x-table :label="'Pay waiting for '.$group['session']->name" :headings="['Instructor', 'Worked from', 'Amount', 'Type', 'Actions']" actions>
                                @foreach ($group['lines'] as $line)
                                    <tr id="earning-{{ $line->id }}" data-testid="waitingRow">
                                        <td><x-person-link :person="$line->person" data-testid="instructor" /></td>
                                        <td data-testid="workedFrom">{{ EarningWords::workedFrom($line) }}</td>
                                        <td data-testid="earningAmount">{{ EarningWords::amount($line) }}</td>
                                        <td data-testid="earningType">{{ EarningWords::type($line, $read) }}</td>
                                        <td>
                                            <div class="btn-list flex-nowrap">
                                                <x-permitted-action operation="approvePersonEarning" label="Approve" testid="approve" small>
                                                    <form method="post" action="{{ route('admin.instructorPay.approve', ['personEarningId' => $line->id]) }}" class="d-inline" data-mh-target="waitingList">
                                                        @csrf
                                                        @method('PUT')
                                                        <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\InstructorPay\ApproveEarning::form($line->id), $line->etag)" />
                                                        <x-button variant="primary" small :of="($line->person->name).'\'s pay'" testid="approve">Approve</x-button>
                                                    </form>
                                                </x-permitted-action>
                                                <x-permitted-action operation="correctPersonEarning" label="Edit amount" testid="changeAmount" small>
                                                    <x-button small :href="route('admin.instructorPay.amount', array_filter(['sessionId' => $line->session->id, 'personEarningId' => $line->id, 'cursor' => $cursor]))" :of="'of '.($line->person->name).'\'s pay'" modal target="waitingList" testid="changeAmount">Edit amount</x-button>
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
                <x-pager :target="\App\Support\Admin\Lists\ListBar::TARGET" :list="$listed" :cursor="$listed->nextCursor" :filters="array_keys($kept)" label="Pages of the pay waiting" footer />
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
                                <td>@if ($asked->session !== null)<a href="{{ route('admin.sessions.show', ['sessionId' => $asked->session->id]) }}">{{ $asked->session->name }}</a>@endif</td>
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
