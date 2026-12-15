{{--
    The Waiting tab of the treasurer's page Reimbursements
    (App\Http\Controllers\Admin\Reimbursements\ShowReimbursementList, PAY-76, PAY-78): the requests that wait
    ($listed, the oldest first, paged by the API's cursor), each a row and its own anchor (`reimbursementRequest-`
    and its id), so a task leads to it: Person, leading to their admin page; Class, where it names one, leading to
    the class; Amount; What for; Way; the receipt, each picture small and opening whole in a new tab; Asked, the day
    it was made; and Approve and Decline, each opening its form in a modal (admin.reimbursements.approve, decline)
    and drawn disabled with the kit's sentence for a person who may not give that answer. Over the list stands the
    list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\Reimbursements\ReimbursementLists::waiting()): Person and Way, sent by its Apply,
    then Clear all, which with the pager redraw the bar and the list in place. The list is the part
    #reimbursementsWaiting, which an answer redraws in place. A request that names a class is also on the page
    Instructor pay; an answer from either is the same act on the one request.
--}}
@use('App\Http\Controllers\Admin\Reimbursements\ReimbursementsTabs')
@use('App\Support\InstructorPay\ReimbursementWords')
<x-layouts.admin :title="ReimbursementsTabs::TITLE">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.reimbursements.head')

    <x-tab-panel>
        <x-list-bar :bar="$bar" label="Waiting" class="mb-3" />
        <x-list-bar.results>
            <x-card title="Waiting" id="reimbursementsWaitingTitle" part="reimbursementsWaiting" flush testid="reimbursementsWaiting">
                @if ($listed->items === [])
                    <x-empty icon="inbox" testid="noReimbursementsWait">{{ $filtered ? 'No reimbursement request in this list waits.' : 'No reimbursement request waits.' }}</x-empty>
                @else
                    <x-table label="Reimbursement requests waiting" :headings="['Person', 'Class', 'Amount', 'What for', 'Way', 'Receipt', 'Asked', 'Actions']" actions>
                        @foreach ($listed->items as $asked)
                            <tr id="reimbursementRequest-{{ $asked->id }}" data-testid="reimbursementRow">
                                <td><x-person-link :person="$asked->person" data-testid="reimbursementPerson" /></td>
                                <td>@if ($asked->session !== null)<a href="{{ route('admin.sessions.show', ['sessionId' => $asked->session->id]) }}" data-testid="reimbursementClass">{{ $asked->session->name }}</a>@else<span class="text-secondary">—</span>@endif</td>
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
                                            <x-button variant="primary" small :href="route('admin.reimbursements.approveForm', ['reimbursementRequestId' => $asked->id])" :of="$asked->person->name.'\'s reimbursement'" modal target="reimbursementsWaiting" testid="approveReimbursement">Approve</x-button>
                                        </x-permitted-action>
                                        <x-permitted-action operation="declineReimbursementRequest" label="Decline" testid="declineReimbursement" small>
                                            <x-button small :href="route('admin.reimbursements.declineForm', ['reimbursementRequestId' => $asked->id])" :of="$asked->person->name.'\'s reimbursement'" modal target="reimbursementsWaiting" testid="declineReimbursement">Decline</x-button>
                                        </x-permitted-action>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-pager :target="\App\Support\Admin\Lists\ListBar::TARGET" :list="$listed" :cursor="$listed->nextCursor" :filters="array_keys(array_diff_key($kept, ['cursor' => true]))" label="Pages of the requests waiting" footer />
            </x-card>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
