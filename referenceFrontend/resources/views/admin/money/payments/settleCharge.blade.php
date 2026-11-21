{{--
    The form that settles a stuck charge by hand (App\Http\Controllers\Admin\Money\Payments\ShowSettleCharge,
    PAY-16): $charge is the charge, whose amount and person the title names, or what it was for where no person is on it yet. The admin states what the
    payment company's own records show: taken, with the company's id for the charge and the day, which
    formFits.js shows only while that is chosen, or not taken. It is a form's own page (<x-modal-page>),
    carrying $idempotencyKey; the API asks a reauthentication each time.
--}}
@use('App\Http\Controllers\Admin\Money\Payments\ShowSettleCharge')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyWords')
@php
    $form = ShowSettleCharge::FORM;
    $title = 'Settle the charge of '.MoneyWords::money($charge->amount).($charge->payer === null ? ' for '.$charge->description : ' to '.$charge->payer->name."'s card");
    $chosen = $faults->form === $form ? (string) old('outcome', '') : '';
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="$title" id="settleCharge" testid="settleChargeForm" save="Record what happened" :back="route('admin.charges.show', ['chargeId' => $charge->id])"
                  :action="route('admin.charges.handSettlement', ['chargeId' => $charge->id])" :refusal="$faults->refusalFor($form)"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $charge->etag)">
        <x-slot:line>Look at the payment company's own records first. Only a charge that has waited past the set time for an answer is settled this way. You will be asked to confirm it is you.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <fieldset class="mb-3">
            <legend class="form-label required">What do the payment company's records show?</legend>
            <label class="form-check">
                <input class="form-check-input" type="radio" name="outcome" value="taken" @checked($chosen === 'taken')>
                <span class="form-check-label">It was charged</span>
            </label>
            <label class="form-check">
                <input class="form-check-input" type="radio" name="outcome" value="notTaken" @checked($chosen === 'notTaken')>
                <span class="form-check-label">Nothing was charged</span>
            </label>
            @if ($faults->fieldFor($form, 'outcome') !== null)
                <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'outcome') }}</div>
            @endif
        </fieldset>
        <div data-mh-shown-when="outcome:taken">
            @include('admin.shared.field', ['form' => $form, 'field' => 'companyReference', 'name' => 'companyReference', 'label' => 'The payment company\'s id for the charge', 'autocomplete' => 'off', 'value' => '', 'hint' => 'As its own records show it.'])
            @include('admin.shared.field', ['form' => $form, 'field' => 'takenOn', 'name' => 'takenOn', 'label' => 'Charge date', 'type' => 'date', 'value' => ''])
        </div>
    </x-modal-page>
</x-layouts.admin>
