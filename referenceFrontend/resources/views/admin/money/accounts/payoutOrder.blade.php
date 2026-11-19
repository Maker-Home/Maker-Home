{{--
    One order to pay credit out (App\Http\Controllers\Admin\Money\Accounts\ShowPayoutOrder, PAY-41,
    SEC-59): $order as read. While it waits the page names the amount, the person and how it is paid,
    and offers Confirm the payout, drawn disabled for a person who may not pay credit out ($mayConfirm), an "are you sure" box whose title and button carry the
    amount and the person, with $confirmKey; until then nothing is spent. Once confirmed, or lapsed, it
    says so.

    Confirm the payout acts in place (public/assets/parts.js), behind its "are you sure": it redraws the
    page's parts, each drawn always, where it is made first (ShowPayoutOrder::ACTS): what waits
    (#payoutActs), the head (#payoutHead) and the summary (#payoutFacts). A press the API asks a
    reauthentication of loads the page with the dialog that confirms it is you, as before.
--}}
@use('App\ApiClient\LedgerPayoutOrderState')
@use('App\Http\Controllers\Admin\Money\Accounts\ShowPayoutOrder')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyWords')
@php
    $amount = MoneyWords::money($order->amount);
@endphp
<x-layouts.admin :title="'Payout of '.$amount">
    <div id="payoutHead" data-mh-part>
        <x-page-header :title="'Payout of '.$amount.' to '.$order->payer->name" :back="route('admin.accounts.show', ['personId' => $order->payer->id])" back-label="Their account">
            <span @class(['badge', 'bg-warning-lt' => $order->state === LedgerPayoutOrderState::Waiting, 'bg-success-lt' => $order->state === LedgerPayoutOrderState::Confirmed, 'bg-secondary-lt' => $order->state !== LedgerPayoutOrderState::Waiting && $order->state !== LedgerPayoutOrderState::Confirmed]) data-testid="payoutState">{{ MoneyWords::payoutState($order->state) }}</span>
        </x-page-header>
    </div>
    @include('admin.shared.done')
    <div id="payoutActs" data-mh-part>
        @if ($order->state === LedgerPayoutOrderState::Waiting)
            <div class="alert alert-info" role="status" data-testid="confirmation">
                <h2 class="h3">Nothing has been spent yet</h2>
                <p>Hand {{ $amount }} to {{ $order->payer->name }} by {{ lcfirst(MoneyWords::outsideMethod($order->method)) }}, then confirm it. Their credit is spent by that amount. You may be asked to confirm it is you.</p>
                @include('admin.shared.formRefusal', ['form' => ShowPayoutOrder::CONFIRM_FORM])
                <x-permitted-action :when="$mayConfirm" label="Confirm the payout" testid="confirmPayout">
                    <x-confirm-action id="confirmPayout" testid="confirmPayout" label="Confirm the payout" tone="primary"
                                      :title="'Pay '.$amount.' of credit out to '.$order->payer->name.'?'" :confirm="'Pay out '.$amount"
                                      :action="route('admin.creditPayouts.confirm', ['creditPayoutOrderId' => $order->id])" :open="$faults->refusalFor(ShowPayoutOrder::CONFIRM_FORM) !== null"
                                      :target="\App\Http\Controllers\Admin\Money\Accounts\ShowPayoutOrder::ACTS">
                        <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $confirmKey }}"></x-slot:fields>
                        <p class="text-secondary">Confirm only once the money has been handed over. It cannot be undone here.</p>
                    </x-confirm-action>
                </x-permitted-action>
            </div>
        @elseif ($order->state === LedgerPayoutOrderState::Lapsed)
            <div class="alert alert-warning" role="status" data-testid="lapsed">This payout was never confirmed and is now too old to confirm. Nothing was spent. Order it again from <a href="{{ route('admin.accounts.show', ['personId' => $order->payer->id]) }}">their account</a>.</div>
        @endif
    </div>
    <x-card title="Summary" id="summaryTitle" part="payoutFacts" testid="summary">
        <dl class="mb-0">
            <dt>Amount</dt><dd data-testid="amount">{{ $amount }}</dd>
            <dt>Paid to</dt><dd><a href="{{ route('admin.people.show', ['personId' => $order->payer->id]) }}" data-testid="payer">{{ $order->payer->name }}</a></dd>
            <dt>Method</dt><dd data-testid="method">{{ MoneyWords::outsideMethod($order->method) }}</dd>
            <dt>Ordered</dt><dd><x-moment :at="$order->orderedAt" /></dd>
            <dt>Confirmed</dt><dd @class(['mb-0' => $order->note === null])>@if ($order->confirmedAt !== null)<x-moment :at="$order->confirmedAt" />@else Not yet @endif</dd>
            @if ($order->note !== null)
                <dt>Note</dt><dd class="mb-0" data-testid="note">{{ $order->note }}</dd>
            @endif
        </dl>
    </x-card>
</x-layouts.admin>
