{{--
    The first step of a refund (App\Http\Controllers\Admin\Money\Payments\ShowRefundForm, PAY-10, W-15
    step 2, W-123 step 3): $payment is the payment, $upTo the most it may give back, typed in to start
    with, and $dues the ids of the lines it paid that are a membership's dues. It asks the amount and why,
    and, for a payment that paid lines, what goes back of each, left empty to take the amount from the
    lines in the order the payment paid them. Where it paid a membership's dues it asks whether the
    member's paid-through day moves back, with no chosen (D223). A payment waiting for a decision paid no
    line, so only the amount and why are asked. Nothing goes back on this step. It is a form's own page
    (<x-modal-page>), carrying $idempotencyKey and the currency the amounts are typed in. Opened from an
    item of the treasurer's queue ($fromItem, App\Http\Controllers\Admin\Money\Payments\RefundOfItem), it
    holds the amount owed and carries the item's lines, and asks neither what goes back of each line nor
    about the paid-through day. Where the address named the item's lines and the item no longer owes any
    of them ($itemGone), it is the plain form with a notice.
--}}
@use('App\Http\Controllers\Admin\Money\MoneyForms')
@use('App\Http\Controllers\Admin\Money\Payments\OrderRefund')
@use('App\Http\Controllers\Admin\Money\Payments\RefundOfItem')
@use('App\Http\Controllers\Admin\Money\Payments\ShowRefundForm')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyAmount')
@use('App\Support\Admin\MoneyWords')
@php
    $form = ShowRefundForm::FORM;
    $title = 'Refund payment '.$payment->reference;
    $typed = $faults->form === $form;
    $movesBack = $typed ? (string) old(OrderRefund::MOVES_BACK, 'no') : 'no';
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="refund" testid="refundForm" save="Order the refund" :back="route('admin.payments.show', ['paymentId' => $payment->id])"
                  :action="route('admin.payments.orderRefund', ['paymentId' => $payment->id])" :refusal="$faults->refusalFor($form)">
        <x-slot:line>Refunded to {{ $payment->payer->name }}, through the payment company that charged it. Nothing is refunded yet: the next page names the amount and the person, and you confirm it there.</x-slot:line>
        @if ($itemGone)
            <div class="alert alert-warning" role="status" data-testid="itemGone">{{ RefundOfItem::GONE }}</div>
        @endif
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ MoneyForms::CURRENCY }}" value="{{ $upTo->currency }}">
        @if ($fromItem !== null)
            @foreach ($fromItem['lines'] as $itemLineId => $itemLineOwed)
                <input type="hidden" name="{{ RefundOfItem::FIELD }}[{{ $itemLineId }}]" value="{{ $itemLineOwed }}">
            @endforeach
        @endif
        @include('admin.shared.field', ['form' => $form, 'field' => 'amount', 'name' => 'amount', 'label' => 'Amount to refund, in '.$upTo->currency, 'required' => true, 'autocomplete' => 'off',
            'value' => MoneyAmount::typed(($fromItem['owed'] ?? $upTo)->amount, $upTo->currency),
            'hint' => match (true) {
                $fromItem !== null => 'At most '.MoneyWords::money($fromItem['owed']).', what is owed back for the canceled event. Tax included.',
                $payment->awaitingDecision => 'At most '.MoneyWords::money($upTo).', the credit this payment left. Tax included.',
                default => 'At most '.MoneyWords::money($upTo).', what is left of the payment to refund. Tax included.',
            }])
        @include('admin.shared.field', ['form' => $form, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'required' => true, 'value' => '', 'hint' => 'Kept with the refund. Admins read it.'])
        @if (! $payment->awaitingDecision && $fromItem === null && $payment->paidLines !== [])
            <fieldset class="mb-3" data-testid="refundLines">
                <legend class="form-label">Amount to refund from each line</legend>
                <div class="form-hint mb-2">Leave these empty to take the amount from the lines in the order the payment paid them. Filled in, they add up to the amount.</div>
                @foreach ($payment->paidLines as $paid)
                    @include('admin.shared.field', ['form' => $form, 'field' => OrderRefund::LINES.'.'.$paid->lineId, 'name' => OrderRefund::LINES.'['.$paid->lineId.']',
                        'label' => $paid->words.' ('.$paid->invoiceReference.'), paid '.MoneyWords::money($paid->amount), 'autocomplete' => 'off', 'value' => ''])
                @endforeach
            </fieldset>
        @endif
        @if ($dues !== [])
            <fieldset class="mb-3" data-testid="movesBack">
                <legend class="form-label">Does the member's paid-through day move back?</legend>
                <label class="form-check">
                    <input class="form-check-input" type="radio" name="{{ OrderRefund::MOVES_BACK }}" value="no" @checked($movesBack !== 'yes')>
                    <span class="form-check-label">No, the day stays where it is</span>
                </label>
                <label class="form-check">
                    <input class="form-check-input" type="radio" name="{{ OrderRefund::MOVES_BACK }}" value="yes" @checked($movesBack === 'yes')>
                    <span class="form-check-label">Yes, the refunded term no longer counts</span>
                </label>
                <div class="form-hint">Only for a refund of the whole of a term's dues. With yes, the membership does not renew until an admin resumes it. Ending the membership is a separate step, on its page.</div>
            </fieldset>
        @endif
    </x-modal-page>
</x-layouts.admin>
