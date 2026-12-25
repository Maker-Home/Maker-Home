{{--
    Assign card, and Replace (App\Http\Controllers\Admin\People\ShowAssignAccessCard, ACC-6, ACC-18): the
    card's number, scanned or typed, and a name, for the person $personId. Where $replaced is one of their
    current cards, the form is titled for it and sends that the new card replaces it. The number's field
    is never given a value, not even after a refusal, and the browser is asked to keep nothing of it; the
    name comes back after a refusal. It is a form's own page (<x-modal-page>): the Access cards card opens
    it in a modal, and it is a page of its own with script off. A refusal comes back here in the server's
    words, beside the field it names. The form carries $idempotencyKey, so a second press assigns one card.
--}}
@use('App\Http\Controllers\Admin\People\ShowAssignAccessCard')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = ShowAssignAccessCard::FORM;
    $title = $replaced === null ? ShowAssignAccessCard::TITLE : 'Replace '.$replaced->name;
    $action = $replaced === null
        ? route('admin.people.accessCards.assign', ['personId' => $personId, ...\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request())])
        : route('admin.people.accessCards.replace', ['personId' => $personId, 'accessCardId' => $replaced->id, ...\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request())]);
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="assignAccessCard" :title="$title" id="assignAccessCard" testid="assignAccessCardForm" save="Assign"
                  :back="route('admin.people.show', ['personId' => $personId, ...\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request())]).'#'.\App\Support\Admin\PersonSections::ACCESS"
                  :action="$action"
                  :refusal="$faults->refusalFor($form)">
        @if ($replaced !== null)
            <x-slot:line>The card it replaces stops working now.</x-slot:line>
        @endif
        @foreach (\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @include('admin.shared.accessCardNumber', ['form' => $form, 'hint' => 'Scan the card, or type its number.'])
        <x-field :form="$form" :faults="$faults" field="name" label="Name" width="medium" hint="Left empty, it is called Card." maxlength="100" autocomplete="off" />
    </x-modal-page>
</x-layouts.admin>
