{{--
    The first step of paying out a person's credit (App\Http\Controllers\Admin\Money\Accounts\ShowOrderPayout,
    PAY-41): $person, and $credit what they have in credit, typed in to start with. It asks how much, how
    it is paid and a note. Nothing is spent on this step: the next page names the amount and the person,
    and you confirm it there. It is a form's own page (<x-modal-page>), carrying $idempotencyKey and the
    currency.
--}}
@use('App\ApiClient\LedgerExternalMethod')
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
    <x-modal-page operation="orderCreditPayout" :title="$title" id="payout" testid="payoutForm" save="Order the payout" :back="route('admin.people.show', ['personId' => $person->id]).'#'.\App\Support\Admin\PersonSections::BILLING"
                  :action="route('admin.accounts.orderPayout', ['personId' => $person->id])" :refusal="$faults->refusalFor($form)">
        <x-slot:line>They have {{ MoneyWords::money($credit) }} in credit. Nothing is spent yet: the next page names the amount and the person, and you confirm it there once the money is handed over.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ MoneyForms::CURRENCY }}" value="{{ $credit->currency }}">
        <x-field :form="$form" :faults="$faults" field="amount" :label="'Amount, in '.$credit->currency" width="short" :value="MoneyAmount::typed($credit->amount, $credit->currency)" required :hint="'At most '.MoneyWords::money($credit).'.'" autocomplete="off" />
        <x-choices class="mb-3" name="method" label="Payment method" required stacked :hide-label="false" :value="$chosen" :error="$faults->fieldFor($form, 'method')"
                   :choices="collect(LedgerExternalMethod::cases())->mapWithKeys(static fn (LedgerExternalMethod $choice): array => [$choice->value => MoneyWords::externalMethod($choice)])->all()" />
        <x-field :form="$form" :faults="$faults" field="note" label="Note" type="textarea" value="" hint="Such as where the check is to go." />
    </x-modal-page>
</x-layouts.admin>
