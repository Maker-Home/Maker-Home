{{--
    The form that settles a stuck refund by hand (App\Http\Controllers\Admin\Money\Payments\ShowSettleRefund,
    PAY-10, PAY-16): $order is the order, whose amount and person the title names. The admin states what
    the payment company's own records show: given back, with the company's id for the refund and the day,
    which formFits.js shows only while that is chosen, or not given back. It is a form's own page
    (<x-modal-page>), carrying $idempotencyKey; the API asks a reauthentication each time.
--}}
@use('App\Http\Controllers\Admin\Money\Payments\ShowSettleRefund')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyWords')
@php
    $form = ShowSettleRefund::FORM;
    $title = 'Settle the refund of '.MoneyWords::money($order->amount).' to '.$order->payer->name;
    $chosen = $faults->form === $form ? (string) old('outcome', '') : '';
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="$title" id="settleRefund" testid="settleRefundForm" save="Record what happened" :back="route('admin.refundOrders.show', ['refundOrderId' => $order->id])"
                  :action="route('admin.refundOrders.handSettlement', ['refundOrderId' => $order->id])" :refusal="$faults->refusalFor($form)"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $order->etag)">
        <x-slot:line>Look at the payment company's own records first. Only a refund that has waited past the set time for an answer is settled this way. You will be asked to confirm it is you.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <fieldset class="mb-3">
            <legend class="form-label required">What do the payment company's records show?</legend>
            <label class="form-check">
                <input class="form-check-input" type="radio" name="outcome" value="givenBack" @checked($chosen === 'givenBack')>
                <span class="form-check-label">The money was refunded</span>
            </label>
            <label class="form-check">
                <input class="form-check-input" type="radio" name="outcome" value="notGivenBack" @checked($chosen === 'notGivenBack')>
                <span class="form-check-label">Nothing was refunded</span>
            </label>
            @if ($faults->fieldFor($form, 'outcome') !== null)
                <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'outcome') }}</div>
            @endif
        </fieldset>
        <div data-mh-shown-when="outcome:givenBack">
            @include('admin.shared.field', ['form' => $form, 'field' => 'companyReference', 'name' => 'companyReference', 'label' => 'The payment company\'s id for the refund', 'autocomplete' => 'off', 'value' => '', 'hint' => 'As its own records show it.'])
            @include('admin.shared.field', ['form' => $form, 'field' => 'givenBackOn', 'name' => 'givenBackOn', 'label' => 'Refund date', 'type' => 'date', 'value' => ''])
        </div>
    </x-modal-page>
</x-layouts.admin>
