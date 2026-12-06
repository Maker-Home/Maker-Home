{{--
    The form that gives a person a sign-in address after a photo ID is checked
    (App\Http\Controllers\Admin\People\ShowChangeSignInAddress, MEM-21): the new address and the type of the
    photo ID checked, with $idempotencyKey, under $title, and under them that the person's personal access
    tokens keep working and, where $signInsRevocable says the admin may revoke them, that they are
    revoked on the Sign-ins and tokens card. It is a form's own page (<x-modal-page>): the
    Sign-in card opens it in a modal, and it is a page of its own with script off. A refusal comes back here
    with the server's words and what was typed.
--}}
@use('App\Http\Controllers\Admin\People\ShowChangeSignInAddress')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = ShowChangeSignInAddress::FORM;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="changeSignInAddressForPerson" :title="$title" id="signInAddress" testid="signInAddressForm" save="Send"
                  :back="route('admin.people.show', ['personId' => $person->id, ...\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request())])"
                  :action="route('admin.people.signInAddress', ['personId' => $person->id, ...\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request())])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>{{ $person->displayName }}</x-slot:line>
        @foreach (\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <x-field :form="$form" :faults="$faults" field="newAddress" label="New sign-in email" type="email" width="long" value="" required autocomplete="off" />
        <x-field :form="$form" :faults="$faults" field="idTypeSeen" label="Photo ID type" width="medium" value="" required hint="Such as a driver license or a passport." autocomplete="off" />
        <p class="mb-0" data-testid="tokensKeepWorking">Their personal access tokens keep working.@if ($signInsRevocable ?? false) Revoke them on the Sign-ins and tokens card if this account may be in the wrong hands.@endif</p>
    </x-modal-page>
</x-layouts.admin>
