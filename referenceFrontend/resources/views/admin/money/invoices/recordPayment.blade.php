{{--
    The form that records a payment made outside the system (App\Http\Controllers\Admin\Money\Invoices\ShowRecordPayment,
    PAY-12, W-15 step 1): $invoice as read. It asks how it was paid, how much, starting at what is owed,
    the day it was received and a note. It pays the lines in their order; what it pays beyond what is
    owed is kept as credit. It is a form's own page (<x-modal-page>), carrying $idempotencyKey and the
    invoice's currency.
--}}
@use('App\ApiClient\LedgerOutsideMethod')
@use('App\Http\Controllers\Admin\Money\Invoices\ShowRecordPayment')
@use('App\Http\Controllers\Admin\Money\MoneyForms')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyAmount')
@use('App\Support\Admin\MoneyWords')
@php
    $form = ShowRecordPayment::FORM;
    $title = 'Record a payment on invoice '.$invoice->reference;
    $chosen = $faults->form === $form ? (string) old('method', '') : '';
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="recordPayment" testid="recordPaymentForm" save="Record the payment" :back="route('admin.invoices.show', ['invoiceId' => $invoice->id])"
                  :action="route('admin.invoices.recordPayment', ['invoiceId' => $invoice->id])" :refusal="$faults->refusalFor($form)">
        <x-slot:line>Money {{ $invoice->payer->name }} paid outside this system. {{ MoneyWords::money($invoice->owed) }} is owed. Anything paid beyond that is kept as credit.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ MoneyForms::CURRENCY }}" value="{{ $invoice->owed->currency }}">
        <fieldset class="mb-3">
            <legend class="form-label required">How it was paid</legend>
            @foreach (LedgerOutsideMethod::cases() as $method)
                <label class="form-check">
                    <input class="form-check-input" type="radio" name="method" value="{{ $method->value }}" @checked($chosen === $method->value)>
                    <span class="form-check-label">{{ MoneyWords::outsideMethod($method) }}</span>
                </label>
            @endforeach
            @if ($faults->fieldFor($form, 'method') !== null)
                <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'method') }}</div>
            @endif
        </fieldset>
        @include('admin.shared.field', ['form' => $form, 'field' => 'amount', 'name' => 'amount', 'label' => 'Amount, in '.$invoice->owed->currency, 'required' => true, 'autocomplete' => 'off', 'value' => MoneyAmount::typed($invoice->owed->amount, $invoice->owed->currency)])
        @include('admin.shared.field', ['form' => $form, 'field' => 'receivedOn', 'name' => 'receivedOn', 'label' => 'The day it was received', 'type' => 'date', 'required' => true, 'value' => ''])
        @include('admin.shared.field', ['form' => $form, 'field' => 'note', 'name' => 'note', 'label' => 'Note', 'type' => 'textarea', 'value' => '', 'hint' => 'Such as the number of the check, or who handed it over.'])
    </x-modal-page>
</x-layouts.admin>
