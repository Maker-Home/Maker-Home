{{--
    The Paid tab of the treasurer's page of instructor pay
    (App\Http\Controllers\Admin\InstructorPay\ShowPersonPayments, INS-6): the payments recorded
    ($listed, the latest day paid first, paged by the API's cursor), each row its own anchor (`payment-`
    and its id): the person paid, whose link sets the filter to their payments; the day paid, which opens
    the payment in a modal (admin.instructorPay.payment); how it was paid; its reference; and its amount,
    the server's. A voided payment says so, with who voided it and why where the answer gives them, and
    offers nothing. A payment that stands offers Void, in a modal, drawn disabled with the kit's sentence
    for a person who may not void a payment. Over the list stands the list's bar (<x-list-bar>, $bar), drawn
    from what the list declares (App\Http\Controllers\Admin\InstructorPay\PaidList): Person and Paid, sent by
    its Apply, then Clear all; a person's link sets Person, and the bar, its links and the pager
    redraw the bar and the list in place. The list is the part #paidList, which a void redraws in place;
    Void carries the list's filters and page ($kept), so it comes back to them.
--}}
@use('App\Http\Controllers\Admin\InstructorPay\PersonPaymentWords')
@use('App\Http\Controllers\Admin\InstructorPay\InstructorPayTabs')
@use('App\Http\Controllers\Admin\InstructorPay\ShowPersonPayments')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
<x-layouts.admin :title="InstructorPayTabs::TITLE">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.instructorPay.head')

    <x-tab-panel>
        <x-list-bar :bar="$bar" label="Paid" class="mb-3" />
        <x-list-bar.results>
            <x-card title="Paid" id="paidTitle" part="paidList" flush testid="paid">
                @if ($listed->items === [])
                    <x-empty icon="inbox" testid="noPayments">{{ $filtered ? 'No payment is in this list.' : 'No payments recorded.' }}</x-empty>
                @else
                    <x-table label="Person payments" :headings="['Person', 'Date paid', 'Method', 'Reference', 'Amount', 'Actions']" actions>
                        @foreach ($listed->items as $payment)
                            <tr id="payment-{{ $payment->id }}" data-testid="paidRow">
                                <td><x-person-link :person="$payment->person" :href="route('admin.instructorPay.paid', [ShowPersonPayments::PERSON => $payment->person->id])" :data-mh-target="\App\Support\Admin\Lists\ListBar::TARGET" data-testid="paidInstructor" /></td>
                                <td>
                                    <a href="{{ route('admin.instructorPay.payments.show', ['personPaymentId' => $payment->id]) }}" data-mh-modal data-mh-target="paidList" data-testid="paidOn">{{ MembershipWords::day($payment->paidOn) }}</a>
                                    @if ($payment->void !== null)
                                        <x-status tone="neutral" class="ms-1" data-testid="voided">Voided</x-status>
                                    @endif
                                </td>
                                <td>{{ MoneyWords::externalMethod($payment->method) }}</td>
                                <td>{{ $payment->reference ?? '—' }}</td>
                                <td data-testid="paidAmount">{{ PersonPaymentWords::amount($payment) }}</td>
                                <td>
                                    @if ($payment->void === null)
                                        <x-permitted-action operation="voidPersonPayment" label="Void" testid="void" small>
                                            <x-button variant="danger" small :href="route('admin.instructorPay.payments.voidForm', ['personPaymentId' => $payment->id, ...$kept])" :of="'the payment to '.($payment->person->name)" modal target="paidList" testid="void">Void</x-button>
                                        </x-permitted-action>
                                    @else
                                        <span class="text-secondary" data-testid="voidedBy">{{ PersonPaymentWords::voided($payment->void) }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-pager :target="\App\Support\Admin\Lists\ListBar::TARGET" :list="$listed" :cursor="$listed->nextCursor" :filters="array_keys(array_diff_key($kept, ['cursor' => true]))" label="Pages of the payments" footer />
            </x-card>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
