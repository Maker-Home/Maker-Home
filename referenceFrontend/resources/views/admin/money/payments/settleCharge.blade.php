{{--
    The form that settles a stuck charge by hand (App\Http\Controllers\Admin\Money\Payments\ShowSettleCharge,
    PAY-16): $charge is the charge, whose amount and person the title names, or what it was for where no person is on it yet. The admin states what the
    payment company's own records show: taken, with the company's id for the charge and the day, which
    shown only while that is chosen (<x-fits>), or not taken. It is a form's own page (<x-modal-page>),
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
    <x-modal-page operation="settleChargeByHand" :title="$title" id="settleCharge" testid="settleChargeForm" save="Record what happened" :back="route('admin.charges.show', ['chargeId' => $charge->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])"
                  :action="route('admin.charges.handSettlement', ['chargeId' => $charge->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])" :refusal="$faults->refusalFor($form)"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $charge->etag)">
        <x-slot:line>Look at the payment company's own records first. Only a charge that has waited past the set time for an answer is settled this way. You will be asked to confirm it is you.</x-slot:line>
        @foreach (\App\Support\Admin\Lists\OpenedFrom::kept(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <x-choices class="mb-3" name="outcome" label="What do the payment company's records show?" required stacked :hide-label="false" :value="$chosen" :error="$faults->fieldFor($form, 'outcome')"
                   :choices="['taken' => 'It was charged', 'notTaken' => 'Nothing was charged']" />
        <x-fits when="outcome:taken" :current="$chosen === '' ? null : $chosen">
            <x-field :form="$form" :faults="$faults" field="providerReference" label="The payment company's id for the charge" width="long" value="" hint="As its own records show it." autocomplete="off" />
            <x-field :form="$form" :faults="$faults" field="takenOn" label="Charge date" type="date" width="short" value="" />
        </x-fits>
    </x-modal-page>
</x-layouts.admin>
