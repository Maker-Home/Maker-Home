{{--
    The Signing card's fields on a document's page, one group of the page's form: whether it must be signed,
    what it is required for, and whether and when signatures expire (CNT-7, AGR-1, AGR-3, AGR-4, MEM-4). $form
    is the form's name, as its refusal names it; $agreement whether it must be signed; $audience whether it is
    for a set of people, when the sentence under Membership says it holds nobody while it is for them; $signing
    the document's terms, or null; $signingKept what was sent, put back after a refusal or a new document's
    Preview; $setOpen whether the terms and, on a document that need not be signed, the tick are open, and
    $clearOpen whether an agreement's tick is, Signing being the agreement manager's alone; $open false on a
    deleted document, when every field is drawn disabled with no sentence, since the head's Save says why. Each
    tick stands after a hidden "0" in its own fieldset, so a tick taken off is told apart from a group not sent,
    and a fieldset drawn disabled is not sent; the save reads no group it did not draw open.
--}}
@use('App\Http\Controllers\Admin\Documents\AgreementInput')
@use('App\Http\Controllers\Admin\Documents\DocumentWords')
@use('App\Support\Admin\AgreementWords')
@use('App\Support\Kit\NoPermission')
@php
    $typed = ($signingKept ?? false) || $faults->form === $form;
    $signed = $typed ? old(AgreementInput::SIGNED, $agreement ? '1' : '0') === '1' : $agreement;
    $holdsNow = $signing?->holdsMembershipsFrom !== null;
    $requiredNow = array_map(static fn (\App\ApiClient\AgreementRequiredFor|string $use): string => $use instanceof \App\ApiClient\AgreementRequiredFor ? $use->value : $use, $signing->requiredFor ?? []);
    $required = [];
    foreach (AgreementInput::REQUIRED_FOR as $value => $field) {
        $required[$value] = $typed ? old($field, in_array($value, $requiredNow, true) ? '1' : '0') === '1' : in_array($value, $requiredNow, true);
    }
    $requiredWords = [
        'membership' => ['Membership', 'Joining asks it before paying. A membership that begins tomorrow or later stays pending until it is signed.'],
        'events' => ['Classes and events', 'Every class and event in the building asks it at registration and check-in. An online session asks none.'],
        'access' => ['Entering the building and using tools', 'Every door and tool asks it. A shop that needs more lists its own on its area.'],
    ];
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
            <fieldset class="mb-3" data-testid="requiredFor">
                <legend class="form-label">Required for</legend>
                <p class="form-hint mt-0">What asks everyone to sign it. A document for a set is asked only of the people in the set.</p>
                @foreach (AgreementInput::REQUIRED_FOR as $value => $field)
                    <input type="hidden" name="{{ $field }}" value="0">
                    <x-field :field="$field" :name="$field" :id="'documentSigning-'.$field" :label="$requiredWords[$value][0]" type="checkbox" value="1" :checked="$required[$value]" :hint="$requiredWords[$value][1]" :testid="$field" />
                    @if ($value === 'membership' && $agreement && $holdsNow && ! $signing->holding)
                        <p class="text-secondary" data-testid="signingNotHolding">Not holding anyone while the document is for {{ lcfirst(DocumentWords::audience($audience ?? null)) }}.</p>
                    @elseif ($value === 'membership' && $agreement && $holdsNow)
                        <p class="text-secondary" data-testid="signingHolds">{{ AgreementWords::holds($signing->holdsMembershipsFrom) }}</p>
                    @endif
                @endforeach
            </fieldset>
            @include('admin.documents.expires', ['form' => $form, 'days' => $signing?->signatureLifetimeDays])
        </fieldset>
    </x-fits>
</fieldset>
