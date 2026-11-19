{{--
    The first step of paying out a person's credit (App\Http\Controllers\Admin\Money\Accounts\ShowOrderPayout,
    PAY-41): $person, and $credit what they have in credit, typed in to start with. It asks how much, how
    it is paid and a note. Nothing is spent on this step: the next page names the amount and the person,
    and you confirm it there. It is a form's own page (<x-modal-page>), carrying $idempotencyKey and the
    currency.
--}}
@use('App\ApiClient\LedgerOutsideMethod')
@use('App\Http\Controllers\Admin\Money\Accounts\ShowOrderPayout')
@use('App\Http\Controllers\Admin\Money\MoneyForms')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyAmount')
@use('App\Support\Admin\MoneyWords')
@php
    $form = ShowOrderPayout::FORM;
    $title = 'Pay out credit to '.$person->displayName;
    $chosen = $faults->form === $form ? (string) old('method', '') : '';
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="payout" testid="payoutForm" save="Order the payout" :back="route('admin.accounts.show', ['personId' => $person->id])"
                  :action="route('admin.accounts.orderPayout', ['personId' => $person->id])" :refusal="$faults->refusalFor($form)">
        <x-slot:line>They have {{ MoneyWords::money($credit) }} in credit. Nothing is spent yet: the next page names the amount and the person, and you confirm it there once the money is handed over.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ MoneyForms::CURRENCY }}" value="{{ $credit->currency }}">
        @include('admin.shared.field', ['form' => $form, 'field' => 'amount', 'name' => 'amount', 'label' => 'Amount, in '.$credit->currency, 'required' => true, 'autocomplete' => 'off', 'value' => MoneyAmount::typed($credit->amount, $credit->currency), 'hint' => 'At most '.MoneyWords::money($credit).'.'])
        <fieldset class="mb-3">
            <legend class="form-label required">Payment method</legend>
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
        @include('admin.shared.field', ['form' => $form, 'field' => 'note', 'name' => 'note', 'label' => 'Note', 'type' => 'textarea', 'value' => '', 'hint' => 'Such as where the check is to go.'])
    </x-modal-page>
</x-layouts.admin>
