{{--
    The Paid tab of the treasurer's page of instructor pay
    (App\Http\Controllers\Admin\InstructorPay\ShowInstructorPayments, INS-6): the payments recorded
    ($listed, the latest day paid first, paged by the API's cursor), each row its own anchor (`payment-`
    and its id): the instructor, whose link sets the filter to their payments; the day paid, which opens
    the payment in a modal (admin.instructorPay.payment); how it was paid; its reference; and its amount,
    the server's. A voided payment says so, with who voided it and why where the answer gives them, and
    offers nothing. A payment that stands offers Void, in a modal, drawn disabled with the kit's sentence
    for a person who may not void a payment. Over the list stands the list's bar (<x-list-bar>, $bar), drawn
    from what the list declares (App\Http\Controllers\Admin\InstructorPay\PaidList): Instructor and Paid, sent by
    its Apply, then Clear all; an instructor's link sets Instructor, and the bar, its links and the pager
    redraw the bar and the list in place. The list is the part #paidList, which a void redraws in place;
    Void carries the list's filters and page ($kept), so it comes back to them.
--}}
@use('App\Http\Controllers\Admin\InstructorPay\InstructorPaymentWords')
@use('App\Http\Controllers\Admin\InstructorPay\InstructorPayTabs')
@use('App\Http\Controllers\Admin\InstructorPay\ShowInstructorPayments')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
<x-layouts.admin :title="InstructorPayTabs::TITLE">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.instructorPay.head')

    <x-tab-panel>
        @include('admin.shared.done')
        <x-list-bar :bar="$bar" label="Paid" class="mb-3" />
        <x-list-bar.results>
            <x-card title="Paid" id="paidTitle" part="paidList" flush testid="paid">
                @if ($listed->items === [])
                    <x-empty icon="inbox" testid="noPayments">{{ $filtered ? 'No payment is in this list.' : 'No payments recorded.' }}</x-empty>
                @else
                    <x-table label="Payments to instructors" :headings="['Instructor', 'Date paid', 'Method', 'Reference', 'Amount', 'Actions']" actions>
                        @foreach ($listed->items as $payment)
                            <tr id="payment-{{ $payment->id }}" data-testid="paidRow">
                                <td><a href="{{ route('admin.instructorPay.paid', [ShowInstructorPayments::INSTRUCTOR => $payment->instructor->id]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}" data-testid="paidInstructor">{{ $payment->instructor->name }}</a></td>
                                <td>
                                    <a href="{{ route('admin.instructorPay.payments.show', ['instructorPaymentId' => $payment->id]) }}" data-mh-modal data-mh-target="paidList" data-testid="paidOn">{{ MembershipWords::day($payment->paidOn) }}</a>
                                    @if ($payment->void !== null)
                                        <span class="badge bg-secondary-lt ms-1" data-testid="voided">Voided</span>
                                    @endif
                                </td>
                                <td>{{ MoneyWords::outsideMethod($payment->method) }}</td>
                                <td>{{ $payment->reference ?? '—' }}</td>
                                <td data-testid="paidAmount">{{ InstructorPaymentWords::amount($payment) }}</td>
                                <td>
                                    @if ($payment->void === null)
                                        <x-permitted-action operation="voidInstructorPayment" label="Void" testid="void" small>
                                            <a class="btn btn-sm btn-outline-danger" href="{{ route('admin.instructorPay.payments.voidForm', ['instructorPaymentId' => $payment->id, ...$kept]) }}" data-mh-modal data-mh-target="paidList" data-testid="void">Void<span class="visually-hidden"> the payment to {{ $payment->instructor->name }}</span></a>
                                        </x-permitted-action>
                                    @else
                                        <span class="text-secondary" data-testid="voidedBy">{{ InstructorPaymentWords::voided($payment->void) }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-admin.pager :target="\App\Support\Admin\Lists\ListBar::TARGET" :list="$listed" :cursor="$listed->nextCursor" :filters="array_keys(array_diff_key($kept, ['cursor' => true]))" label="Pages of the payments" footer />
            </x-card>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
