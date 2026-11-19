{{--
    Email the link, under More on step 1 of onboarding (App\Http\Controllers\Portal\Onboarding\ShowEmailLink,
    MEM-22, AGR-6), a form's own page (<x-modal-page>) that the person's page opens in the modal, made for
    a phone. Agreement is a choice among $agreements, those the person is not current in, drawn only where
    there are several. Where an address is on record ($onRecord) the line says the link goes there and the
    field is "Or another email address", sent only where typed; otherwise the field is "Email address".
    Send posts `delivery` `email` with $idempotencyKey, so a second press sends no second link. A refusal
    comes back here in the server's words: at the field where it names `email`, with what was typed, and
    otherwise at the top.
--}}
@use('App\Services\Portal\OnboardingSignatureRequests')
@use('App\Services\Portal\TeachingSignatureRequests')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = OnboardingSignatureRequests::EMAIL_FORM;
    $refusal = $faults->refusalFor($form);
    $emailFault = $faults->fieldFor($form, TeachingSignatureRequests::EMAIL);
    $agreementFault = $faults->fieldFor($form, OnboardingSignatureRequests::AGREEMENT);
    $chosen = $refusal !== null ? old(OnboardingSignatureRequests::AGREEMENT) : null;
    $chosen = is_string($chosen) ? $chosen : null;
@endphp
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" id="emailLink" testid="emailLinkForm" save="Send"
                  :back="$back" :action="$action" :refusal="$emailFault === null && $agreementFault === null ? $refusal : null">
        <x-slot:line>For {{ $person->displayName }}.@if ($onRecord) It goes to the email address on their record.@endif</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ TeachingSignatureRequests::DELIVERY }}" value="email">
        @if (count($agreements) > 1)
            <div class="mb-3">
                <label class="form-label required" for="{{ $form }}-agreementKey">Agreement</label>
                <select @class(['form-select', 'is-invalid' => $agreementFault !== null]) id="{{ $form }}-agreementKey" name="{{ OnboardingSignatureRequests::AGREEMENT }}" required data-testid="emailLinkAgreement"
                        @if ($agreementFault !== null) aria-invalid="true" aria-describedby="{{ $form }}-agreementKey-error" @endif>
                    <option value="">Choose an agreement</option>
                    @foreach ($agreements as $agreement)
                        <option value="{{ $agreement->agreementKey }}" @selected($chosen === $agreement->agreementKey)>{{ $agreement->name }}</option>
                    @endforeach
                </select>
                @if ($agreementFault !== null)
                    <div class="invalid-feedback" id="{{ $form }}-agreementKey-error">{{ $agreementFault }}</div>
                @endif
            </div>
        @elseif (count($agreements) === 1)
            <input type="hidden" name="{{ OnboardingSignatureRequests::AGREEMENT }}" value="{{ $agreements[0]->agreementKey }}">
        @endif
        @include('admin.shared.field', ['form' => $form, 'field' => TeachingSignatureRequests::EMAIL, 'name' => TeachingSignatureRequests::EMAIL, 'label' => $onRecord ? 'Or another email address' : 'Email address',
            'type' => 'email', 'required' => ! $onRecord, 'autocomplete' => 'off', 'testid' => 'emailLinkAddress'])
    </x-modal-page>
</x-layouts.portal>
