{{--
    The form that corrects one line (App\Http\Controllers\Admin\Money\Invoices\ShowAdjustInvoice, PAY-5,
    W-15 step 3): $invoice and $line as read. It asks whether the amount is waived, which forgives what is
    owed and leaves the payer what the line was for, or voided, which takes it back and gives back as
    credit what was paid beyond what the line then stands at; how much, tax included; and why. It is a
    form's own page (<x-modal-page>), carrying $idempotencyKey and the invoice's currency.
--}}
@use('App\Http\Controllers\Admin\Money\Invoices\ShowAdjustInvoice')
@use('App\Http\Controllers\Admin\Money\MoneyForms')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyWords')
@php
    $form = ShowAdjustInvoice::FORM;
    $title = 'Adjust '.$line->words;
    $chosen = $faults->form === $form ? (string) old('type', '') : '';
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="adjust" testid="adjustForm" save="Adjust the line" :back="route('admin.invoices.show', ['invoiceId' => $invoice->id])"
                  :action="route('admin.invoices.adjustments', ['invoiceId' => $invoice->id, 'lineId' => $line->id])" :refusal="$faults->refusalFor($form)">
        <x-slot:line>On invoice {{ $invoice->reference }} to {{ $invoice->payer->name }}. It charges {{ MoneyWords::money($line->total) }}, and {{ MoneyWords::money($line->owed) }} is still owed. The line itself is never changed: the correction is kept beside it.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ MoneyForms::CURRENCY }}" value="{{ $line->total->currency }}">
        <fieldset class="mb-3">
            <legend class="form-label required">What happens to the amount</legend>
            <label class="form-check">
                <input class="form-check-input" type="radio" name="type" value="waive" @checked($chosen === 'waive')>
                <span class="form-check-label">Waive it: it is forgiven, and the payer keeps what the line was for</span>
            </label>
            <label class="form-check">
                <input class="form-check-input" type="radio" name="type" value="void" @checked($chosen === 'void')>
                <span class="form-check-label">Void it: it should never have been charged, and what was paid of it comes back as credit</span>
            </label>
            @if ($faults->fieldFor($form, 'type') !== null)
                <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'type') }}</div>
            @endif
        </fieldset>
        @include('admin.shared.field', ['form' => $form, 'field' => 'amount', 'name' => 'amount', 'label' => 'Amount, in '.$line->total->currency, 'required' => true, 'autocomplete' => 'off', 'value' => '', 'hint' => 'Tax included. A waived amount is at most what is still owed.'])
        @include('admin.shared.field', ['form' => $form, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'required' => true, 'value' => ''])
    </x-modal-page>
</x-layouts.admin>
