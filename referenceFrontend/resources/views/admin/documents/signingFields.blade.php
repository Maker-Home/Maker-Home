{{--
    The Signing card's fields on a document's page (App\Http\Controllers\Admin\Documents\ShowDocument, CNT-7,
    AGR-1, AGR-3, MEM-4), one group of the page's form, which its Save sends ($form is the form's name, as
    its refusal names it): It must be signed, a tick, on for an agreement ($agreement); and, shown while it is
    on (<x-fits>), Hold a membership until it is signed, a tick, with under it on an agreement that holds
    one the sentence of the day it holds from (AgreementWords::holds()), or, where the answer says it holds
    nobody now (`holding` false) since it is for a set of people ($audience), that it holds nobody while it is for
    them, and whether signatures expire, with
    the days a signature counts (admin.documents.expires), from $signing, the document's terms or null. Each
    tick stands after a hidden "0" in its own fieldset, so a tick taken off is told apart from a group not
    sent. After a refusal what was sent is put back, and the server's refusal of the tick stands at it.

    Signing is the agreement manager's alone: $setOpen (setDocumentSigning) opens the terms and, on a document
    that need not be signed, the tick; $clearOpen (clearDocumentSigning) opens the tick of an agreement. Where
    the person may make neither call, the whole group is drawn in a disabled fieldset with the kit's sentence,
    holding the values as they stand, which say no more than the card said before: whether it must be signed,
    whether it holds a membership and from which day, and how long a signature counts. Where the person may
    set and not clear, the tick of an agreement is drawn disabled with the kit's sentence and the terms open.
    A fieldset drawn disabled is not sent, and the save reads no group it did not draw open. A deleted
    document ($open false) draws every field disabled with no sentence: the head's Save says why.
--}}
@use('App\Http\Controllers\Admin\Documents\AgreementInput')
@use('App\Http\Controllers\Admin\Documents\DocumentWords')
@use('App\Support\Admin\AgreementWords')
@use('App\Support\Kit\NoPermission')
@php
    $typed = $faults->form === $form;
    $signed = $typed ? old(AgreementInput::SIGNED, $agreement ? '1' : '0') === '1' : $agreement;
    $holdsNow = $signing?->holdsMembershipsFrom !== null;
    $holds = $typed ? old(AgreementInput::HOLDS, $holdsNow ? '1' : '0') === '1' : $holdsNow;
    $tickOpen = $agreement ? $clearOpen : $setOpen;
    $groupOpen = $setOpen || $clearOpen;
    $signedFault = $faults->fieldFor($form, AgreementInput::SIGNED);
@endphp
<fieldset class="mb-0" @disabled(! $groupOpen) data-testid="signingGroup">
    <legend class="visually-hidden">Signing</legend>
    @if (! $groupOpen && $open)
        <div class="form-hint mb-2" data-testid="signingNoPermission">{{ NoPermission::WORDS }}</div>
    @endif
    <fieldset class="mb-0" @disabled(! $tickOpen) data-testid="signingTick">
        <legend class="visually-hidden">It must be signed</legend>
        @if ($groupOpen && ! $tickOpen && $open)
            <div class="form-hint mb-2" data-testid="signingTickNoPermission">{{ NoPermission::WORDS }}</div>
        @endif
        <input type="hidden" name="{{ AgreementInput::SIGNED }}" value="0">
        <x-field field="signing" :name="AgreementInput::SIGNED" id="documentSigned" label="It must be signed" type="checkbox" value="1" :checked="$signed" :error="$signedFault"
                 hint="People who can read it will be asked to sign it." testid="signed" />
    </fieldset>
    <x-fits :when="AgreementInput::SIGNED.':1'" :current="$signed ? '1' : '0'" data-testid="signingTerms">
        <fieldset class="mb-0" @disabled(! $setOpen)>
            <legend class="visually-hidden">Its terms</legend>
            <input type="hidden" name="{{ AgreementInput::HOLDS }}" value="0">
            <x-field field="holds" :name="AgreementInput::HOLDS" id="documentSigningHolds" label="Hold a membership until it is signed" type="checkbox" value="1" :checked="$holds" hint="A membership that begins tomorrow or later stays pending until its member signs this. Nobody who has already joined goes back to pending." testid="holdsMemberships" />
            @if ($agreement && $holdsNow && ! $signing->holding)
                <p class="text-secondary" data-testid="signingNotHolding">Not holding anyone while the document is for {{ lcfirst(DocumentWords::audience($audience ?? null)) }}.</p>
            @elseif ($agreement && $holdsNow)
                <p class="text-secondary" data-testid="signingHolds">{{ AgreementWords::holds($signing->holdsMembershipsFrom) }}</p>
            @endif
            @include('admin.documents.expires', ['form' => $form, 'days' => $signing?->signatureLifetimeDays])
        </fieldset>
    </x-fits>
</fieldset>
