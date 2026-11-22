{{--
    The form that raises an invoice by hand (App\Http\Controllers\Admin\Money\Invoices\ShowRaiseInvoice,
    PAY-19, D268): $person is who pays it, $currency the organization's, which amounts are typed in. Its
    lines, one empty line to start, with Remove on each and "+ Add line" under them (<x-repeater>,
    admin.money.invoices.raiseLine, which says what a line holds); a line left empty is not sent. Then the
    reason the payer reads, and the day it is due, empty for today. Charging it to the saved card is a
    second step, on the invoice's page. It is a form's own page (<x-modal-page>), carrying
    $idempotencyKey. It is a full-width form: on a desktop the lines stand on the left and the reason and
    the day on the right.
--}}
@use('App\Http\Controllers\Admin\Money\Invoices\ShowRaiseInvoice')
@use('App\Http\Controllers\Admin\Money\MoneyForms')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = ShowRaiseInvoice::FORM;
    $title = 'Create an invoice for '.$person->displayName;
    $typed = $faults->form === $form;
    $lines = [];
    foreach ($typed && is_array(old('lines')) ? array_keys(old('lines')) : [] as $place) {
        $lines[(int) $place] = [];
    }
@endphp
<x-layouts.admin :title="$title" width="full">
    <x-modal-page :title="$title" id="raiseInvoice" testid="raiseForm" save="Create the invoice" width="full" :back="route('admin.accounts.show', ['personId' => $person->id])"
                  :action="route('admin.invoices.raise', ['personId' => $person->id])" :refusal="$faults->refusalFor($form)">
        <x-slot:line>{{ $person->displayName }} is told of it. Charging it to their saved card is a separate step, on the invoice's page. Tax is added as the tax table says.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ MoneyForms::CURRENCY }}" value="{{ $currency }}">
        <fieldset class="mb-3" data-testid="raiseLines">
            <legend class="form-label">Lines</legend>
            <p class="form-hint mt-0">The payer reads each description, such as A replaced saw blade.</p>
            <x-repeater name="lines" thing="line" :rows="$lines" :blank="[]" row="admin.money.invoices.raiseLine" :with="['form' => $form, 'faults' => $faults, 'currency' => $currency]" />
        </fieldset>
        <div data-testid="raiseFacts">
            @include('admin.shared.field', ['form' => $form, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'required' => true, 'value' => '', 'hint' => 'The payer reads it.'])
            @include('admin.shared.field', ['form' => $form, 'field' => 'dueOn', 'name' => 'dueOn', 'label' => 'Due on', 'type' => 'date', 'value' => '', 'hint' => 'Leave it empty for today.'])
        </div>
    </x-modal-page>
</x-layouts.admin>
