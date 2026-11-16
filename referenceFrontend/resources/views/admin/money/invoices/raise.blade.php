{{--
    The form that raises an invoice by hand (App\Http\Controllers\Admin\Money\Invoices\ShowRaiseInvoice,
    PAY-19, D268): $person is who pays it, $currency the organization's, which amounts are typed in, and
    $lineCount the lines offered, each its type (a fee, a materials fee or a fee for not coming), its
    words and its amount before tax; a line left empty is not sent. Then the reason the payer reads, the
    day it is due, empty for today, and whether it blocks new registrations until it is paid. Charging it
    to the saved card is a second step, on the invoice's page. It is a form's own page (<x-modal-page>),
    carrying $idempotencyKey.
--}}
@use('App\ApiClient\RaiseInvoiceRequestLinesType')
@use('App\Http\Controllers\Admin\Money\Invoices\ShowRaiseInvoice')
@use('App\Http\Controllers\Admin\Money\MoneyForms')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = ShowRaiseInvoice::FORM;
    $title = 'Raise an invoice to '.$person->name;
    $typed = $faults->form === $form;
    $types = [RaiseInvoiceRequestLinesType::Fee->value => 'Fee', RaiseInvoiceRequestLinesType::MaterialsFee->value => 'Materials fee', RaiseInvoiceRequestLinesType::NoShowFee->value => 'No-show fee'];
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="raiseInvoice" testid="raiseForm" save="Raise the invoice" :back="route('admin.accounts.show', ['personId' => $person->id])"
                  :action="route('admin.invoices.raise', ['personId' => $person->id])" :refusal="$faults->refusalFor($form)">
        <x-slot:line>{{ $person->name }} is told of it. Charging it to their saved card is a separate step, on the invoice's page. Tax is added as the tax table says.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ MoneyForms::CURRENCY }}" value="{{ $currency }}">
        @for ($place = 0; $place < $lineCount; $place++)
            @php
                $chosen = $typed ? (string) old('lines.'.$place.'.type', 'fee') : 'fee';
            @endphp
            <fieldset class="mb-3" data-testid="raiseLine">
                <legend class="form-label">Line {{ $place + 1 }}{{ $place > 0 ? ', if there is one' : '' }}</legend>
                <div class="mb-2">
                    <label class="form-label" for="raiseInvoice-lines-{{ $place }}-type">Type</label>
                    <select class="form-select" id="raiseInvoice-lines-{{ $place }}-type" name="lines[{{ $place }}][type]">
                        @foreach ($types as $value => $label)
                            <option value="{{ $value }}" @selected($chosen === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                @include('admin.shared.field', ['form' => $form, 'field' => 'lines.'.$place.'.words', 'name' => 'lines['.$place.'][words]', 'label' => 'What it is for', 'autocomplete' => 'off', 'value' => '', 'hint' => $place === 0 ? 'As the payer reads it, such as A replaced saw blade.' : null])
                @include('admin.shared.field', ['form' => $form, 'field' => 'lines.'.$place.'.amount', 'name' => 'lines['.$place.'][amount]', 'label' => 'Amount before tax, in '.$currency, 'autocomplete' => 'off', 'value' => ''])
            </fieldset>
        @endfor
        @include('admin.shared.field', ['form' => $form, 'field' => 'reason', 'name' => 'reason', 'label' => 'Why it is raised', 'type' => 'textarea', 'required' => true, 'value' => '', 'hint' => 'The payer reads it.'])
        @include('admin.shared.field', ['form' => $form, 'field' => 'dueOn', 'name' => 'dueOn', 'label' => 'Due on', 'type' => 'date', 'value' => '', 'hint' => 'Leave it empty for today.'])
        <div class="mb-3">
            <label class="form-check">
                <input class="form-check-input" type="checkbox" name="blocksRegistrations" value="1" @checked($typed && old('blocksRegistrations') === '1')>
                <span class="form-check-label">Block new registrations until it is paid</span>
            </label>
        </div>
    </x-modal-page>
</x-layouts.admin>
