{{--
    The Payments page (App\Http\Controllers\Admin\Money\Payments\ListPayments, PAY-5, ADM-1): $payments is
    a page of the API's list, the newest first, and $cursor the page's cursor. Over it stand the chips of
    All payments and To recover, which lead to two pages, and the list's bar (<x-list-bar>, $bar), drawn
    from what the list declares (App\Http\Controllers\Admin\Money\Payments\PaymentList): Views, with the
    saved views of the list's report, and Clear all. The one filter is the payer, which the Billing tab of a person's
    page sets: it has no pill and is said in a line, with Show every payment, which clears it. The header
    leads to the charges and the refunds stuck at the payment company. A refusal of a saved view's Save
    view, Share, Unshare or Delete is shown above the bar. Each row names the payer
    first, with where the payment waits for the treasurer's decision, and a voided payment marked Voided
    with its reason; then the day it was received, how it
    was made, its amount, what its refunds gave back and what of it is credit; and last, muted, the
    payment's reference, which leads to its page with the list's address ($from), so that page steps
    through the list. On a phone the table is a stack of blocks.
    The line that says a filter was set from another page is a part (ListBar::ELSEWHERE), and its link
    that drops the filter redraws it in place with the list's bar and results.
--}}
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
<x-layouts.admin title="Payments">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header part="tabHead" title="Payments">
        Every payment received, the newest first. Open one to refund it or to see what it paid.
        <x-slot:actions>
            <div class="btn-list">
                <x-button :href="route('admin.charges.stuck')" testid="stuckChargesLink">Stuck charges</x-button>
                <x-button :href="route('admin.refundOrders.stuck')" testid="stuckRefundsLink">Stuck refunds</x-button>
            </div>
        </x-slot:actions>
    </x-page-header>
    @include('admin.money.payments.filter', ['at' => 'all'])

    <x-tab-panel>
        @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])
        <div id="{{ \App\Support\Admin\Lists\ListBar::ELSEWHERE }}" data-mh-part>
            @foreach ($bar->setElsewhere as $payer)
                <p class="mb-3" data-testid="payerFilter">
                    {{ $payments->items !== [] ? 'Showing the payments of '.$payments->items[0]->payer->name.'.' : 'Showing the payments of one person.' }}
                    <a href="{{ $payer->clear }}" data-mh-target="listElsewhere listBar listResults">Show every payment</a>
                </p>
            @endforeach
        </div>

        <x-list-bar :bar="$bar" label="Payments" class="mb-3" />

        <x-list-bar.results>
            <x-card title="Payments" id="paymentsTitle" flush testid="payments">
                @if ($payments->items === [])
                    <x-empty testid="noPayments">{{ $bar->setElsewhere !== [] ? 'This person has made no payment.' : 'No payment yet.' }}</x-empty>
                @else
                    <x-table label="Payments" :headings="['Payer', 'Received', 'Method', 'Amount', 'Refunded', 'Credit', 'Payment']">
                        @foreach ($payments->items as $payment)
                            <tr data-testid="paymentRow">
                                <td>
                                    <x-person-link :person="$payment->payer" />
                                    @if ($payment->awaitingDecision)
                                        <x-status tone="warning" class="ms-1" data-testid="awaitingDecision">Waiting for a decision</x-status>
                                    @endif
                                    @if ($payment->voidedAt !== null)
                                        <x-status class="ms-1" data-testid="paymentVoided">Voided</x-status>
                                        <span class="d-block text-secondary" data-testid="paymentVoidReason">{{ $payment->voidReason }}</span>
                                    @endif
                                </td>
                                <td>{{ MembershipWords::day($payment->receivedOn) }}</td>
                                <td>{{ MoneyWords::method($payment->method) }}</td>
                                <td data-testid="paymentAmount">{{ MoneyWords::money($payment->amount) }}</td>
                                <td>{{ MoneyWords::isNothing($payment->refunded) ? '—' : MoneyWords::money($payment->refunded) }}</td>
                                <td>{{ MoneyWords::isNothing($payment->leftAsCredit) ? '—' : MoneyWords::money($payment->leftAsCredit) }}</td>
                                <td><a class="text-secondary" href="{{ route('admin.payments.show', ['paymentId' => $payment->id, ...$from]) }}" data-testid="paymentLink">{{ $payment->reference }}</a></td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-pager :list="$payments" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.payments.index', $kept) : null"
                               :previous="$payments->previousCursor !== null ? route('admin.payments.index', [...$kept, 'cursor' => $payments->previousCursor]) : null"
                               :next="$payments->nextCursor !== null ? route('admin.payments.index', [...$kept, 'cursor' => $payments->nextCursor]) : null" label="Pages of the payments" />
            </x-card>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
