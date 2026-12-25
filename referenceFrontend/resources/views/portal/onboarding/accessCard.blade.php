{{--
    Assign card, step 4 of onboarding (App\Http\Controllers\Portal\Onboarding\ShowAssignCard, MEM-22,
    ACC-6, ACC-18), a form's own page (<x-modal-page>) that the person's page opens in the modal, made for
    a phone. Card number is the one field every form that assigns a card draws (admin.shared.accessCardNumber):
    focused, so the desk reader types the number into it and its Enter sends the form, never given a
    value, not even after a refusal, and kept by the browser nowhere. Name may be left empty, and the card
    is then called Card; it comes back after a refusal. Assign sends it to $action; Cancel goes back to
    $back. A refusal comes back here in the server's words, beside the field it names. The form carries
    $idempotencyKey, so a second press assigns one card.
--}}
@use('App\Http\Controllers\Portal\Onboarding\AssignCard')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = AssignCard::FORM;
@endphp
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" id="assignAccessCard" testid="assignAccessCardForm" save="Assign"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @include('admin.shared.accessCardNumber', ['form' => $form, 'hint' => 'Hold the card to the desk reader, or type its number.'])
        <x-field :form="$form" :faults="$faults" field="name" label="Name" width="medium" hint="What the card is listed by." testid="cardName" maxlength="100" autocomplete="off" placeholder="Card" />
    </x-modal-page>
</x-layouts.portal>
