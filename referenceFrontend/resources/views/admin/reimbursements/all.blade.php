{{--
    The All tab of the treasurer's page Reimbursements
    (App\Http\Controllers\Admin\Reimbursements\ShowReimbursementList, PAY-77, PAY-78): every request ($listed, the
    oldest first, paged by the API's cursor), each a row and its own anchor (`reimbursementRequest-` and its id):
    Person; Class, where it names one; Amount, with what was approved where it differs; What for; Way; where it
    stands, with the treasurer's reason under it; Asked, the day it was made; Books, for a person who may read
    the postings ($books), where a credited request's posting stands, or a paid-out one's person payment's
    ($postings, by the request's id), blank while unpaid; and, on a request that may be voided
    now as the server says ($asked->voidable), Void, opening its form in a modal (admin.reimbursements.void), drawn
    disabled with the kit's sentence for a person who may not void one; a request approved paid out whose line is
    paid says Paid. Over the list stands the list's bar (<x-list-bar>, $bar,
    App\Http\Controllers\Admin\Reimbursements\ReimbursementLists::all()): Person, Stands and Way, sent by its Apply,
    then Clear all, which with the pager redraw the bar and the list in place. The list is the part
    #reimbursementsAll, which a void redraws in place.
--}}
@use('App\Http\Controllers\Admin\Reimbursements\ReimbursementsTabs')
@use('App\Support\InstructorPay\ReimbursementWords')
@use('App\Support\Admin\AccountingWords')
<x-layouts.admin :title="ReimbursementsTabs::TITLE">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.reimbursements.head')

    <x-tab-panel>
        <x-list-bar :bar="$bar" label="All" class="mb-3" />
        <x-list-bar.results>
            <x-card title="All" id="reimbursementsAllTitle" part="reimbursementsAll" flush testid="reimbursementsAll">
                @if ($listed->items === [])
                    <x-empty icon="inbox" testid="noReimbursements">{{ $filtered ? 'No reimbursement request is in this list.' : 'No reimbursement request has been asked for.' }}</x-empty>
                @else
                    <x-table label="Reimbursement requests" :headings="['Person', 'Class', 'Amount', 'What for', 'Way', 'Stands', 'Asked', ...($books ? ['Books'] : []), 'Actions']" actions>
                        @foreach ($listed->items as $asked)
                            <tr id="reimbursementRequest-{{ $asked->id }}" data-testid="reimbursementRow">
                                <td><x-person-link :person="$asked->person" data-testid="reimbursementPerson" /></td>
                                <td>@if ($asked->session !== null)<a href="{{ route('admin.sessions.show', ['sessionId' => $asked->session->id]) }}" data-testid="reimbursementClass">{{ $asked->session->name }}</a>@else<span class="text-secondary">—</span>@endif</td>
                                <td data-testid="reimbursementAmount">{{ ReimbursementWords::amount($asked) }}</td>
                                <td>{{ $asked->description }}</td>
                                <td data-testid="reimbursementMethod">{{ ReimbursementWords::method($asked) }}</td>
                                <td>
                                    <x-status :tone="ReimbursementWords::tone($asked)" data-testid="reimbursementState">{{ ReimbursementWords::state($asked) }}</x-status>
                                    @if ($asked->paid)
                                        <x-status tone="neutral" class="ms-1" data-testid="reimbursementPaid">Paid</x-status>
                                    @endif
                                    @if ($asked->reason !== null)
                                        <span class="d-block text-secondary small" data-testid="reimbursementReason">{{ $asked->reason }}</span>
                                    @endif
                                </td>
                                <td><x-moment :at="$asked->createdAt" day /></td>
                                @if ($books)
                                    <td data-testid="reimbursementBooks">
                                        @if (($postings[$asked->id] ?? null) !== null)
                                            <x-status :tone="AccountingWords::tone($postings[$asked->id]->state)">{{ AccountingWords::state($postings[$asked->id]->state) }}</x-status>
                                        @endif
                                    </td>
                                @endif
                                <td>
                                    @if ($asked->voidable)
                                        <x-permitted-action operation="voidReimbursementRequest" label="Void" testid="voidReimbursement" small>
                                            <x-button variant="danger" small :href="route('admin.reimbursements.voidForm', ['reimbursementRequestId' => $asked->id])" :of="$asked->person->name.'\'s reimbursement'" modal target="reimbursementsAll" testid="voidReimbursement">Void</x-button>
                                        </x-permitted-action>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-pager :target="\App\Support\Admin\Lists\ListBar::TARGET" :list="$listed" :cursor="$listed->nextCursor" :filters="array_keys(array_diff_key($kept, ['cursor' => true]))" label="Pages of the requests" footer />
            </x-card>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
