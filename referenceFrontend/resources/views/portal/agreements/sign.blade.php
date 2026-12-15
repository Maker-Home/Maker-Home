{{--
    The page of its own that signs an agreement
    (App\Http\Controllers\Portal\Agreements\ShowSignAgreement), at the reading width: the way back to where
    it was opened from, one line that says it is signed once and kept on the profile, the whole text of the
    version it signs, drawn as that version is drawn ($text, <x-feature::documents.version-body>), and at its foot the form: the required tick box "I have
    read this and I agree.", the full name typed as it is signed, and one button (docs/design.md D282). It is a plain form, so it works with script off. Where the person has signed it
    already ($signedOn), it says so with the day and draws no form. Where they signed an earlier version
    and must sign this one by a day ($signAhead), it says both days in place of the line that it is signed
    once, and draws the form. A refusal of the form is drawn above
    the name, in the server's words, with the name typed put back. For a person under 18 ($minor) it says
    a parent or guardian signs it too, and where their own part is signed and only the parent or
    guardian's is left ($ownSigned), it says so and draws no form. The page is one element marked
    data-mh-modal-body, so that, opened from a session's own page, public/assets/modal.js shows it in the
    dialog over that page, and signing redraws the parts its link names.
--}}
@use('App\Http\Controllers\Portal\Agreements\SignAgreement')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = SignAgreement::FORM;
    $refusal = $faults->refusalFor($form);
@endphp
<x-layouts.portal :title="$title" width="reading">
    <section data-mh-modal-body data-mh-modal-title-id="agreementTitle" aria-labelledby="agreementTitle" data-testid="agreementPage">
        <x-page-header :title="$title" :back="$back" :back-label="$backLabel" title-id="agreementTitle" />
        @if ($signedOn !== null)
            <x-alert tone="success" data-testid="agreementSigned">You signed it on {{ $signedOn }}. It is kept on your profile.</x-alert>
        @elseif ($signAhead !== null)
            <p data-testid="agreementSignAhead">{{ $signAhead['signedOn'] === null ? 'You signed an earlier version.' : 'You signed an earlier version on '.$signAhead['signedOn'].'.' }} Sign this one by {{ $signAhead['by'] }}.</p>
        @else
            <p data-testid="agreementOnce">You sign it once. It is kept on your profile and counts for every class and event.</p>
        @endif
        @if ($minor && $ownSigned)
            <x-alert tone="info" data-testid="agreementOwnSigned">{{ \App\Http\Controllers\Portal\Agreements\ShowSignAgreement::OWN_SIGNED }}</x-alert>
        @elseif ($minor && $signedOn === null)
            <p data-testid="agreementGuardianToo">{{ \App\Http\Controllers\Portal\Agreements\ShowSignAgreement::GUARDIAN_TOO }}</p>
        @endif
        <section class="card mb-3" aria-label="The text of {{ $title }}" data-testid="agreementText">
            <div class="card-body">
                <x-feature::documents.version-body :body="$text" :files="$files" :address="$address" />
            </div>
        </section>
        @if ($signedOn === null && ! $ownSigned)
            <form method="post" action="{{ $action }}" class="card" data-testid="agreementSignForm">
                <div class="card-body">
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
                    @foreach ($carried as $field => $value)
                        <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                    @endforeach
                    @if ($refusal !== null)
                        <x-refusal :refusal="$refusal->withoutFields([\App\Support\Portal\AgreementTick::FIELD, 'nameAsSigned'])" />
                    @endif
                    @include('portal.shared.agreeBox')
                    <x-field :form="$form" :faults="$faults" field="nameAsSigned" label="Full name" width="long" hint="Typing your full name and pressing Sign is your signature." autocomplete="name" />
                    <x-button variant="primary" testid="agreementSignButton" class="w-100">Sign</x-button>
                </div>
            </form>
        @endif
    </section>
</x-layouts.portal>
