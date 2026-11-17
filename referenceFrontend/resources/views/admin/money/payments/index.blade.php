{{--
    The Payments page (App\Http\Controllers\Admin\Money\Payments\ListPayments, PAY-5, ADM-1): $payments is
    a page of the API's list, the newest first, $cursor the page's cursor, $chargeNotAnId whether the box that opens a charge was given something that is not an id, and $personId the one payer the
    list is kept to, from a person's account page, or null. Each row names the payment by its reference,
    which leads to its page, its payer, the day it was received, how it was made, its amount, what its
    refunds gave back and what of it is credit, and says where it waits for the treasurer's decision. A
    box opens a charge by its id, as a line of the system log names a stuck one. On a phone the table is
    a stack of blocks.
--}}
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@php
    $kept = array_filter(['personId' => $personId]);
    $payer = $personId !== null && $payments->items !== [] ? $payments->items[0]->payer->name : null;
@endphp
<x-layouts.admin title="Payments">
    <x-page-header title="Payments">
        Every payment received, the newest first. Open one to refund it or to see what it paid.
    </x-page-header>
    @include('admin.shared.done')
    @if ($chargeNotAnId)
        <div class="alert alert-warning" role="status" data-testid="chargeNotAnId">That is not the id of a charge. Copy it whole from where it is named, such as a line of the system log.</div>
    @endif
    @if ($personId !== null)
        <p class="mb-3" data-testid="payerFilter">
            {{ $payer !== null ? 'Showing the payments of '.$payer.'.' : 'Showing the payments of one person.' }}
            <a href="{{ route('admin.payments.index') }}">Show every payment</a>
        </p>
    @endif
    <x-card title="Payments" id="paymentsTitle" flush testid="payments">
        @if ($payments->items === [])
            <x-empty testid="noPayments">{{ $personId !== null ? 'This person has made no payment.' : 'No payment yet.' }}</x-empty>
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
        <x-admin.pager footer :first="$cursor !== null ? route('admin.payments.index', $kept) : null"
                       :next="$payments->nextCursor !== null ? route('admin.payments.index', [...$kept, 'cursor' => $payments->nextCursor]) : null" label="Pages of the payments" />
    </x-card>
    <x-card title="Open a charge" id="findChargeTitle" testid="findCharge">
        <form method="get" action="{{ route('admin.charges.find') }}" role="search" aria-label="Open a charge by its id">
            <label class="form-label" for="chargeId">The charge's id</label>
            <div class="input-group">
                <input type="text" class="form-control" id="chargeId" name="chargeId" autocomplete="off" aria-describedby="chargeIdHint">
                <button type="submit" class="btn btn-outline-primary">Open</button>
            </div>
            <div class="form-hint" id="chargeIdHint">A charge that waits too long for the payment company is named by its id in the system log. Open it here to settle it manually.</div>
        </form>
    </x-card>
</x-layouts.admin>
