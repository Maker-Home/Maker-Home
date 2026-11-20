{{--
    Bind a card, and Replace (App\Http\Controllers\Admin\People\ShowBindAccessCard, ACC-6, ACC-18): the
    card's number, scanned or typed, and a name, for the person $personId. Where $replaced is one of their
    current cards, the form is titled for it and sends that the new card replaces it. The number's field
    is never given a value, not even after a refusal, and the browser is asked to keep nothing of it; the
    name comes back after a refusal. It is a form's own page (<x-modal-page>): the Access cards card opens
    it in a modal, and it is a page of its own with script off. A refusal comes back here in the server's
    words, beside the field it names.
--}}
@use('App\Http\Controllers\Admin\People\BindAccessCard')
@use('App\Http\Controllers\Admin\People\ShowBindAccessCard')
@php
    $form = ShowBindAccessCard::FORM;
    $numberFault = $faults->fieldFor($form, 'number');
    $title = $replaced === null ? ShowBindAccessCard::TITLE : 'Replace '.$replaced->name;
    $action = $replaced === null
        ? route('admin.people.accessCards.bind', ['personId' => $personId])
        : route('admin.people.accessCards.replace', ['personId' => $personId, 'accessCardId' => $replaced->id]);
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="bindAccessCard" testid="bindAccessCardForm" save="Bind"
                  :back="route('admin.people.access', ['personId' => $personId])"
                  :action="$action"
                  :refusal="$faults->refusalFor($form)">
        @if ($replaced !== null)
            <x-slot:line>The card it replaces stops working now.</x-slot:line>
        @endif
        <div class="mb-3">
            <label class="form-label required" for="bindAccessCard-number">Card number</label>
            <input type="text" @class(['form-control', 'is-invalid' => $numberFault !== null]) id="bindAccessCard-number" name="{{ BindAccessCard::NUMBER }}"
                   autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" required maxlength="64" autofocus data-testid="cardNumber"
                   @if ($numberFault !== null) aria-invalid="true" @endif
                   aria-describedby="bindAccessCard-number-hint{{ $numberFault !== null ? ' bindAccessCard-number-error' : '' }}">
            <div class="form-hint" id="bindAccessCard-number-hint">Scan the card, or type its number.</div>
            @if ($numberFault !== null)
                <div class="invalid-feedback" id="bindAccessCard-number-error">{{ $numberFault }}</div>
            @endif
        </div>
        @include('admin.shared.field', ['form' => $form, 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'maxlength' => 100, 'autocomplete' => 'off', 'hint' => 'Left empty, it is called Card.'])
    </x-modal-page>
</x-layouts.admin>
