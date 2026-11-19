{{--
    The form that records money given back outside the system (App\Http\Controllers\Admin\Money\Payments\ShowOutsideRefundForm,
    PAY-10, W-15 step 4, W-16): $payment is the payment, $upTo the most that can be recorded, and
    $disputes the disputes of it the refund may answer, as when the bank took the money back and no report
    came. It asks how much, the day it went back, why, and the dispute, with none chosen. The payment's
    credit is given back first, then what it paid of its lines. It is a form's own page (<x-modal-page>),
    carrying $idempotencyKey and the currency; the API asks a recent reauthentication. Opened from an
    item of the treasurer's queue ($fromItem, App\Http\Controllers\Admin\Money\Payments\RefundOfItem), it
    holds the amount owed and carries the item's lines, so the amount comes off those lines alone. Where
    the address named the item's lines and the item no longer owes any of them ($itemGone), it is the plain
    form with a notice.
--}}
@use('App\Http\Controllers\Admin\Money\MoneyForms')
@use('App\Http\Controllers\Admin\Money\Payments\RefundOfItem')
@use('App\Http\Controllers\Admin\Money\Payments\ShowOutsideRefundForm')
@use('App\Support\Admin\MoneyAmount')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyWords')
@php
    $form = ShowOutsideRefundForm::FORM;
    $title = 'Record a refund made outside';
    $chosen = $faults->form === $form ? (string) old('disputeId', '') : '';
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="outsideRefund" testid="outsideRefundForm" save="Record the refund" :back="route('admin.payments.show', ['paymentId' => $payment->id])"
                  :action="route('admin.payments.recordOutsideRefund', ['paymentId' => $payment->id])" :refusal="$faults->refusalFor($form)">
        <x-slot:line>Money of payment {{ $payment->reference }} that was refunded to {{ $payment->payer->name }} outside this system: cash handed back, a refund made in the payment company's own pages, or a chargeback. Nothing is sent to anyone.</x-slot:line>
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
        @include('admin.shared.field', ['form' => $form, 'field' => 'amount', 'name' => 'amount', 'label' => 'Amount refunded, in '.$upTo->currency, 'required' => true, 'autocomplete' => 'off',
            'value' => $fromItem === null ? '' : MoneyAmount::typed($fromItem['owed']->amount, $upTo->currency),
            'hint' => $fromItem === null ? 'At most '.MoneyWords::money($upTo).'. What the payment left as credit is refunded first, then what it paid.' : 'At most '.MoneyWords::money($fromItem['owed']).', what is owed back for the canceled event.'])
        @include('admin.shared.field', ['form' => $form, 'field' => 'givenBackOn', 'name' => 'givenBackOn', 'label' => 'Refund date', 'type' => 'date', 'required' => true, 'value' => ''])
        @include('admin.shared.field', ['form' => $form, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'required' => true, 'value' => ''])
        @if ($disputes !== [])
            <fieldset class="mb-3" data-testid="disputeChoice">
                <legend class="form-label">The dispute it answers</legend>
                <label class="form-check">
                    <input class="form-check-input" type="radio" name="disputeId" value="" @checked($chosen === '')>
                    <span class="form-check-label">None</span>
                </label>
                @foreach ($disputes as $place => $disputeId)
                    <label class="form-check">
                        <input class="form-check-input" type="radio" name="disputeId" value="{{ $disputeId }}" @checked($chosen === $disputeId)>
                        <span class="form-check-label">{{ count($disputes) === 1 ? 'The dispute of this payment' : 'Dispute '.($place + 1).' of this payment' }}</span>
                    </label>
                @endforeach
                <div class="form-hint">Choose it for a chargeback.</div>
            </fieldset>
        @endif
    </x-modal-page>
</x-layouts.admin>
