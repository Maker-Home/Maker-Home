{{--
    The form that raises an invoice by hand (App\Http\Controllers\Admin\Money\Invoices\ShowRaiseInvoice,
    PAY-19, D268): $person is who pays it, $currency the organization's, which amounts are typed in. Its
    lines, a table, none to start, under the headings Type, Description and the amount before tax in
    $currency, with Remove on each and "+ Add line" under them (<x-repeater>, admin.money.invoices.raiseLine,
    which says what a line holds), and the refusal of a form sent with no
    line above them; a line left empty is not sent. Then the reason the payer reads, and the day it is
    due, empty for today. Charging it to the saved card is a second step, on the invoice's page. It is a
    form's own page (<x-modal-page>), carrying $idempotencyKey. It is a full-width form: the lines take the
    whole row, and the reason and the day stand under them.
--}}
@use('App\Http\Controllers\Admin\Money\Invoices\ShowRaiseInvoice')
@use('App\Http\Controllers\Admin\Money\MoneyForms')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = ShowRaiseInvoice::FORM;
    $title = 'Create an invoice for '.$person->displayName;
    $typed = $faults->form === $form;
    $linesFault = $faults->fieldFor($form, 'lines');
    $lines = [];
    foreach ($typed && is_array(old('lines')) ? array_keys(old('lines')) : [] as $place) {
        $lines[(int) $place] = [];
    }
@endphp
<x-layouts.admin :title="$title" width="full">
    <x-modal-page operation="raiseInvoice" :title="$title" id="raiseInvoice" testid="raiseForm" save="Create the invoice" width="full" :back="route('admin.people.show', ['personId' => $person->id]).'#'.\App\Support\Admin\PersonSections::BILLING"
                  :action="route('admin.invoices.raise', ['personId' => $person->id])" :refusal="$faults->refusalFor($form)">
        <x-slot:line>{{ $person->displayName }} is told of it. Charging it to their saved card is a separate step, on the invoice's page. Tax is added as the tax table says.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ MoneyForms::CURRENCY }}" value="{{ $currency }}">
        <fieldset class="mb-3 mh-modal__wide" data-testid="raiseLines">
            <legend class="form-label">Lines</legend>
            <p class="form-hint mt-0">The payer reads each description, such as A replaced saw blade.</p>
            @if ($linesFault !== null)
                <div class="invalid-feedback d-block mb-2" id="{{ $form }}-lines-error">{{ $linesFault }}</div>
            @endif
            <x-repeater name="lines" thing="line" :rows="$lines" :blank="[]" row="admin.money.invoices.raiseLine"
                        :columns="['Type' => 'text', 'Description' => 'text', 'Amount before tax, in '.$currency => 'money']" :with="['form' => $form, 'faults' => $faults, 'currency' => $currency]" />
        </fieldset>
        <div data-testid="raiseFacts">
            <x-field :form="$form" :faults="$faults" field="reason" label="Reason" type="textarea" value="" required hint="The payer sees this on the invoice." />
            <x-field :form="$form" :faults="$faults" field="dueOn" label="Due on" type="date" width="short" value="" hint="Leave it empty for today." />
        </div>
    </x-modal-page>
</x-layouts.admin>
