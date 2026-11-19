{{--
    The form that gives a person a sign-in address after a photo ID is checked
    (App\Http\Controllers\Admin\People\ShowChangeSignInAddress, MEM-21): the new address and the type of the
    photo ID checked, with $idempotencyKey, under $title, and under them that the person's personal access
    tokens keep working. It is a form's own page (<x-modal-page>): the
    Sign-in card opens it in a modal, and it is a page of its own with script off. A refusal comes back here
    with the server's words and what was typed.
--}}
@use('App\Http\Controllers\Admin\People\ShowChangeSignInAddress')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = ShowChangeSignInAddress::FORM;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="signInAddress" testid="signInAddressForm" save="Save"
                  :back="route('admin.people.show', ['personId' => $person->id])"
                  :action="route('admin.people.signInAddress', ['personId' => $person->id])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>{{ $person->displayName }}</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @include('admin.shared.field', ['form' => $form, 'field' => 'newAddress', 'name' => 'newAddress', 'label' => 'New sign-in email', 'type' => 'email', 'required' => true, 'autocomplete' => 'off', 'value' => ''])
        @include('admin.shared.field', ['form' => $form, 'field' => 'idTypeSeen', 'name' => 'idTypeSeen', 'label' => 'Photo ID type', 'required' => true, 'autocomplete' => 'off', 'hint' => 'Such as a driver license or a passport.', 'value' => ''])
        <p class="mb-0" data-testid="tokensKeepWorking">Their personal access tokens keep working.</p>
    </x-modal-page>
</x-layouts.admin>
