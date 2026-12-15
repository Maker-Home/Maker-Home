{{--
    The page of its own that signs an agreement held seats ask, for a person who registers without
    signing in (App\Http\Controllers\Public\Sessions\ShowPurchaseAgreement), at the reading width in the
    public layout: the way back to the session, one line that says for whom it is signed, the whole text of
    the version it signs, drawn as that version is drawn ($text, <x-feature::documents.version-body>), and at its foot the form: the name typed as it is
    signed and one button. For a child it says it is signed as their parent or guardian. It is a plain
    form, so it works with script off. Where it is signed already ($signed) it says so and draws no form.
    A refusal of the form is drawn above the name, in the server's words, with the name typed put back.
    The page is one element marked data-mh-modal-body, so that, opened from the session's own page,
    public/assets/modal.js shows it in the dialog over that page, and signing loads the session's page again.
--}}
@use('App\Http\Controllers\Public\Sessions\SignPurchaseAgreement')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = SignPurchaseAgreement::FORM;
    $refusal = $faults->refusalFor($form);
@endphp
<x-layouts.public :title="$title" width="reading" :site-name="$organizationName">
    <section data-mh-modal-body data-mh-modal-title-id="purchaseAgreementTitle" aria-labelledby="purchaseAgreementTitle" data-testid="purchaseAgreementPage">
        <x-page-header :title="$title" :back="$back" :back-label="$backLabel" title-id="purchaseAgreementTitle" />
        @if ($signed)
            <x-alert tone="success" data-testid="purchaseAgreementSigned">This is signed {{ $forWhom }}.</x-alert>
        @elseif ($forChild)
            <p data-testid="purchaseAgreementFor">You sign this {{ $forWhom }}, as their parent or guardian.</p>
        @else
            <p data-testid="purchaseAgreementFor">You sign this {{ $forWhom }}. It is kept on your record once you are registered.</p>
        @endif
        @if ($readRefusal !== null)
            <x-refusal :refusal="$readRefusal" />
        @else
            <section class="card mb-3" aria-label="{{ $title }}" data-testid="purchaseAgreementText">
                <div class="card-body">
                    <x-feature::documents.version-body :body="$text" :files="$files" :address="$address" />
                </div>
            </section>
            @if (! $signed)
                <form method="post" action="{{ $action }}" class="card" data-testid="purchaseAgreementForm" data-mh-page>
                    <div class="card-body">
                        @csrf
                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
                        @if ($refusal !== null)
                            <x-refusal :refusal="$refusal" />
                        @endif
                        <x-field :form="$form" :faults="$faults" field="nameAsSigned" label="Your name, as you sign it" width="long" hint="Typing your name and pressing Sign is your signature." autocomplete="name" />
                        <x-button variant="primary" testid="purchaseAgreementSign" class="w-100">Sign</x-button>
                    </div>
                </form>
            @endif
        @endif
    </section>
</x-layouts.public>
