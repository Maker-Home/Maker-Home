{{--
    The form that records a payment made outside the system (App\Http\Controllers\Admin\Money\Invoices\ShowRecordPayment,
    PAY-12, W-15 step 1): $invoice as read. It asks how it was paid, how much, starting at what is owed,
    the day it was received and a note. It pays the lines in their order; what it pays beyond what is
    owed is kept as credit. It is a form's own page (<x-modal-page>), carrying $idempotencyKey and the
    invoice's currency.
--}}
@use('App\ApiClient\LedgerExternalMethod')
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
    <x-modal-page operation="recordExternalPayment" :title="$title" id="recordPayment" testid="recordPaymentForm" save="Record the payment" :back="route('admin.invoices.show', ['invoiceId' => $invoice->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])"
                  :action="route('admin.invoices.recordPayment', ['invoiceId' => $invoice->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])" :refusal="$faults->refusalFor($form)">
        <x-slot:line>Money {{ $invoice->payer->name }} paid outside this system. {{ MoneyWords::money($invoice->owed) }} is owed. Anything paid beyond that is kept as credit.</x-slot:line>
        @foreach (\App\Support\Admin\Lists\OpenedFrom::kept(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ MoneyForms::CURRENCY }}" value="{{ $invoice->owed->currency }}">
        <x-choices class="mb-3" name="method" label="Payment method" required stacked :hide-label="false" :value="$chosen" :error="$faults->fieldFor($form, 'method')"
                   :choices="collect(LedgerExternalMethod::cases())->mapWithKeys(static fn (LedgerExternalMethod $choice): array => [$choice->value => MoneyWords::externalMethod($choice)])->all()" />
        <x-field :form="$form" :faults="$faults" field="amount" :label="'Amount, in '.$invoice->owed->currency" width="short" :value="MoneyAmount::typed($invoice->owed->amount, $invoice->owed->currency)" required autocomplete="off" />
        <x-field :form="$form" :faults="$faults" field="receivedOn" label="The day it was received" type="date" width="short" value="" required />
        <x-field :form="$form" :faults="$faults" field="note" label="Note" type="textarea" value="" hint="Such as the number of the check, or who handed it over." />
    </x-modal-page>
</x-layouts.admin>
