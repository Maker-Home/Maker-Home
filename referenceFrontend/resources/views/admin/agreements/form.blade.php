{{--
    The form that makes an agreement or changes one (App\Http\Controllers\Admin\Agreements\ShowAgreementForm,
    AGR-1, AGR-3). $agreement is the agreement changed, or null for a new one. Both ask its name, whether
    it holds a membership until it is signed, and whether signatures expire (admin.agreements.expires), with
    "no" chosen for a new one. A new one also asks its key and the text of its first version, which take
    effect at once and never change, and $idempotencyKey, the key its save sends, so a second press makes no
    second agreement. It is a form's own page (<x-modal-page>): the list opens it in a
    modal, and it is a page of its own with script off.
--}}
@use('App\Http\Controllers\Admin\Agreements\SaveAgreement')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = SaveAgreement::FORM;
    $title = $agreement === null ? 'Add an agreement' : 'Edit '.$agreement->name;
    $typed = $faults->form === $form;
    $holds = $typed ? old('holdsMemberships') === '1' : $agreement?->holdsMembershipsFrom !== null;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="$title" id="agreement" testid="agreementForm" :save="$agreement === null ? 'Publish it' : 'Save the changes'" :method="$agreement === null ? 'post' : 'patch'"
                  :back="route('admin.agreements.index')" :action="$agreement === null ? route('admin.agreements.add') : route('admin.agreements.change', ['agreementKey' => $agreement->key])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>{{ $agreement === null ? 'Its text is published immediately, as version 1, and people sign it from then on.' : 'Its wording is changed by publishing a new version.' }}</x-slot:line>
        @include('admin.shared.field', ['form' => $form, 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'value' => $agreement?->name, 'hint' => 'As people read it, such as Liability waiver.'])
        @if ($agreement === null)
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            @include('admin.shared.field', ['form' => $form, 'field' => 'key', 'name' => 'key', 'label' => 'Key', 'required' => true, 'autocomplete' => 'off', 'hint' => 'A short name for the system: a lower-case letter, then letters and digits, with no spaces, such as liabilityWaiver. It never changes.'])
            @include('admin.shared.field', ['form' => $form, 'field' => 'text', 'name' => 'text', 'label' => 'Text', 'type' => 'textarea', 'rows' => 12, 'required' => true, 'hint' => 'Exactly what people sign. Each line is a paragraph. A published text is never changed.'])
        @endif
        <div class="mb-3">
            <label class="form-check">
                <input class="form-check-input" type="checkbox" name="holdsMemberships" value="1" @checked($holds) aria-describedby="agreementHoldsHint">
                <span class="form-check-label">Hold a membership until this is signed</span>
            </label>
            <div class="form-hint" id="agreementHoldsHint">A membership that begins tomorrow or later stays pending until its member signs this. Nobody who has already joined goes back to pending.</div>
        </div>
        @include('admin.agreements.expires', ['form' => $form, 'days' => $agreement?->signatureLifetimeDays])
    </x-modal-page>
</x-layouts.admin>
