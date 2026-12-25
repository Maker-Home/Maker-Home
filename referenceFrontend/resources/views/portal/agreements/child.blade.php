{{--
    The page on which a parent or guardian signs their part of their child's agreement
    (App\Http\Controllers\Portal\Agreements\ShowChildAgreement), at the reading width: the way back
    ($back, $backLabel) to the page it was opened from, the child's registrations or the child's page, kept in
    the form ($carried), whom it is for, who has signed its two parts so far ($signedBy), the whole text of the
    version it signs, drawn as that version is drawn ($text, <x-feature::documents.version-body>), and at its foot the guardian's part: the required tick box,
    their full legal name, and Sign. Where the guardian's part is signed already ($signed), it says who
    has signed, as the agreements card does, and draws no form. A refusal of the form is drawn inside it, in the server's words, with the name typed put
    back. The page is one element marked data-mh-modal-body, so the child's page shows it in its modal,
    and signing closes the modal and redraws the child's card of agreements; with script off it is a page
    of its own and its form an ordinary form.
--}}
@use('App\Http\Controllers\Portal\Agreements\ShowChildAgreement')
@use('App\Http\Controllers\Portal\Agreements\SignChildAgreement')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Portal\AgreementTick')
@php
    $form = SignChildAgreement::FORM;
    $refusal = $faults->refusalFor($form);
@endphp
<x-layouts.portal :title="$title" width="reading">
    <section data-mh-modal-body data-mh-modal-title-id="childAgreementTitle" aria-labelledby="childAgreementTitle" data-testid="childAgreementPage">
        <x-page-header :title="$title" :back="$back" :back-label="$backLabel" title-id="childAgreementTitle" />
        <p data-testid="childAgreementFor">For {{ $childName }}. {{ $childName }} signs, and a parent or guardian signs.</p>
        @if ($signed && $signedBy !== null)
            <x-alert tone="success" data-testid="childAgreementSigned">{{ $signedBy }}</x-alert>
        @elseif ($signedBy !== null)
            <p data-testid="minorSignedBy">{{ $signedBy }}</p>
        @endif
        <section class="card mb-3" aria-label="{{ $title }}" data-testid="agreementText">
            <div class="card-body">
                <x-feature::documents.version-body :body="$text" :files="$files" :address="$address" :level="1" />
            </div>
        </section>
        @if (! $signed)
            <form method="post" action="{{ $action }}" class="card" data-testid="childAgreementSignForm">
                <div class="card-body">
                    <h2 class="card-title">A parent or guardian signs</h2>
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
                    @foreach ($carried as $field => $value)
                        <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                    @endforeach
                    @if ($refusal !== null)
                        <x-refusal :refusal="$refusal->withoutFields([AgreementTick::FIELD, 'nameAsSigned'])" />
                    @endif
                    @include('portal.shared.agreeBox', ['agreeLabel' => \App\Http\Controllers\Public\Signing\ShowSignatureRequest::AGREE])
                    <x-field :form="$form" :faults="$faults" field="nameAsSigned" :label="ShowChildAgreement::NAME_LABEL" width="long" autocomplete="name" />
                    <x-button variant="primary" testid="childAgreementSignButton" class="w-100">Sign</x-button>
                </div>
            </form>
        @endif
    </section>
</x-layouts.portal>
