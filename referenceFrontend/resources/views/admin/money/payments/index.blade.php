{{--
    The Payments page (App\Http\Controllers\Admin\Money\Payments\ListPayments, PAY-5, ADM-1): $payments is
    a page of the API's list, the newest first, and $cursor the page's cursor. Over it stand the chips of
    All payments and To recover, which lead to two pages, and the list's bar (<x-list-bar>, $bar), drawn
    from what the list declares (App\Http\Controllers\Admin\Money\Payments\PaymentList): Views, with the
    saved views of the list's report, and Clear all. The one filter is the payer, which a person's account
    page sets: it has no pill and is said in a line, with Show every payment, which clears it. The header
    leads to the charges and the refunds stuck at the payment company, and offers Export of the list's
    report with the payer, drawn disabled for a person who may not run reports. A refusal of Export, or of
    a saved view's Save view, Share, Unshare or Delete, is shown above the bar. Each row names the payment
    by its reference, which leads to its page, its payer, the day it was received, how it was made, its
    amount, what its refunds gave back and what of it is credit, and says where it waits for the
    treasurer's decision. On a phone the table is a stack of blocks.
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
                <a class="btn btn-outline-secondary" href="{{ route('admin.charges.stuck') }}" data-testid="stuckChargesLink">Stuck charges</a>
                <a class="btn btn-outline-secondary" href="{{ route('admin.refundOrders.stuck') }}" data-testid="stuckRefundsLink">Stuck refunds</a>
                @if ($bar->export !== null)
                    <x-admin.list-export :report="$bar->export->report" :parameters="$bar->export->parameters" :sort="$bar->export->sort" :list="$bar->export->list" />
                @endif
            </div>
        </x-slot:actions>
    </x-page-header>
    @include('admin.money.payments.filter', ['at' => 'all'])

    <x-tab-panel>
        @include('admin.shared.done')
        @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Reports\ExportListReport::FORM])
        @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])
        <div id="{{ \App\Support\Admin\Lists\ListBar::ELSEWHERE }}" data-mh-part>
            @foreach ($bar->setElsewhere as $payer)
                <p class="mb-3" data-testid="payerFilter">
                    {{ $payments->items !== [] ? 'Showing the payments of '.$payments->items[0]->payer->name.'.' : 'Showing the payments of one person.' }}
                    <a href="{{ $payer->clear }}" data-mh-target="listElsewhere listBar listResults listExport">Show every payment</a>
                </p>
            @endforeach
        </div>

        <x-list-bar :bar="$bar" label="Payments" class="mb-3" />

        <x-list-bar.results>
            <x-card title="Payments" id="paymentsTitle" flush testid="payments">
                @if ($payments->items === [])
                    <x-empty testid="noPayments">{{ $bar->setElsewhere !== [] ? 'This person has made no payment.' : 'No payment yet.' }}</x-empty>
                @else
                    <x-table label="Payments" :headings="['Payment', 'Payer', 'Received', 'Method', 'Amount', 'Refunded', 'Credit']">
                        @foreach ($payments->items as $payment)
                            <tr data-testid="paymentRow">
                                <td>
                                    <a href="{{ route('admin.payments.show', ['paymentId' => $payment->id]) }}" data-testid="paymentLink">{{ $payment->reference }}</a>
                                    @if ($payment->awaitingDecision)
                                        <span class="badge bg-warning-lt ms-1" data-testid="awaitingDecision">Waiting for a decision</span>
                                    @endif
                                </td>
                                <td>{{ $payment->payer->name }}</td>
                                <td>{{ MembershipWords::day($payment->receivedOn) }}</td>
                                <td>{{ MoneyWords::method($payment->method) }}</td>
                                <td data-testid="paymentAmount">{{ MoneyWords::money($payment->amount) }}</td>
                                <td>{{ MoneyWords::isNothing($payment->refunded) ? '—' : MoneyWords::money($payment->refunded) }}</td>
                                <td>{{ MoneyWords::isNothing($payment->leftAsCredit) ? '—' : MoneyWords::money($payment->leftAsCredit) }}</td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-admin.pager :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.payments.index', $kept) : null"
                               :next="$payments->nextCursor !== null ? route('admin.payments.index', [...$kept, 'cursor' => $payments->nextCursor]) : null" label="Pages of the payments" />
            </x-card>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
