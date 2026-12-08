{{--
    The form that corrects one line (App\Http\Controllers\Admin\Money\Invoices\ShowAdjustInvoice, PAY-5,
    W-15 step 3): $invoice and $line as read. It asks whether the amount is waived, which forgives what is
    owed and leaves the payer what the line was for, or voided, which takes it back and gives back as
    credit what was paid beyond what the line then stands at; how much, tax included; and why, which the payer sees on the invoice. It is a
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
    <x-modal-page operation="createInvoiceAdjustment" :title="$title" id="adjust" testid="adjustForm" save="Adjust the line" :back="route('admin.invoices.show', ['invoiceId' => $invoice->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])"
                  :action="route('admin.invoices.adjustments', ['invoiceId' => $invoice->id, 'lineId' => $line->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])" :refusal="$faults->refusalFor($form)">
        <x-slot:line>On invoice {{ $invoice->reference }} to {{ $invoice->payer->name }}. It charges {{ MoneyWords::money($line->total) }}, and {{ MoneyWords::money($line->owed) }} is still owed. The line itself is never changed: the correction is kept beside it.</x-slot:line>
        @foreach (\App\Support\Admin\Lists\OpenedFrom::kept(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ MoneyForms::CURRENCY }}" value="{{ $line->total->currency }}">
        <x-choices class="mb-3" name="type" label="What happens to the amount" required stacked :hide-label="false" :value="$chosen" :error="$faults->fieldFor($form, 'type')"
                   :choices="['waive' => 'Waive it: it is forgiven, and the payer keeps what the line was for', 'void' => 'Void it: it should never have been charged, and what was paid of it comes back as credit']" />
        <x-field :form="$form" :faults="$faults" field="amount" :label="'Amount, in '.$line->total->currency" width="short" value="" required hint="Tax included. A waived amount is at most what is still owed." autocomplete="off" />
        <x-field :form="$form" :faults="$faults" field="reason" label="Reason" type="textarea" value="" required hint="The payer sees this on the invoice." />
    </x-modal-page>
</x-layouts.admin>
