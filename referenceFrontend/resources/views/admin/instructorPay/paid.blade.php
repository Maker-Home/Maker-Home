{{--
    The Paid tab of the treasurer's page of instructor pay
    (App\Http\Controllers\Admin\InstructorPay\ShowInstructorPayments, INS-6): the payments recorded
    ($listed, the latest day paid first, paged by the API's cursor), each row its own anchor (`payment-`
    and its id): the instructor, whose link sets the filter to their payments; the day paid, which opens
    the payment in a modal (admin.instructorPay.payment); how it was paid; its reference; and its amount,
    the server's. A voided payment says so, with who voided it and why where the answer gives them, and
    offers nothing. A payment that stands offers Void, in a modal, drawn disabled with the kit's sentence
    for a person who may not void a payment. The filter by instructor
    ($instructor) is said in a line, with Show every payment, which clears it. The list, the line and the
    pager are the part #paidList, which the filter, the pager and a void redraw in place.
--}}
@use('App\Http\Controllers\Admin\InstructorPay\InstructorPaymentWords')
@use('App\Http\Controllers\Admin\InstructorPay\InstructorPayTabs')
@use('App\Http\Controllers\Admin\InstructorPay\ShowInstructorPayments')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@php
    $kept = array_filter([ShowInstructorPayments::INSTRUCTOR => $instructor, 'cursor' => $cursor]);
@endphp
<x-layouts.admin :title="InstructorPayTabs::TITLE">
    @include('admin.instructorPay.head')

    <x-tab-panel>
        @include('admin.shared.done')
        <x-card title="Paid" id="paidTitle" part="paidList" flush testid="paid">
            @if ($instructor !== null)
                <p class="card-body mb-0 pb-0" data-testid="instructorFilter">
                    {{ $listed->items !== [] ? 'Showing the payments to '.$listed->items[0]->instructor->name.'.' : 'Showing the payments to one instructor.' }}
                    <a href="{{ route('admin.instructorPay.paid') }}" data-mh-target="paidList" data-testid="everyPayment">Show every payment</a>
                </p>
            @endif
            @if ($listed->items === [])
                <x-empty icon="inbox" testid="noPayments">No payments recorded.</x-empty>
            @else
                <x-table label="Payments to instructors" :headings="['Instructor', 'Date paid', 'Method', 'Reference', 'Amount', 'Actions']" actions>
                    @foreach ($listed->items as $payment)
                        <tr id="payment-{{ $payment->id }}" data-testid="paidRow">
                            <td><a href="{{ route('admin.instructorPay.paid', [ShowInstructorPayments::INSTRUCTOR => $payment->instructor->id]) }}" data-mh-target="paidList" data-testid="paidInstructor">{{ $payment->instructor->name }}</a></td>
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
            <x-admin.pager target="paidList" :list="$listed" :cursor="$listed->nextCursor" :filters="[ShowInstructorPayments::INSTRUCTOR]" label="Pages of the payments" footer />
        </x-card>
    </x-tab-panel>
</x-layouts.admin>
