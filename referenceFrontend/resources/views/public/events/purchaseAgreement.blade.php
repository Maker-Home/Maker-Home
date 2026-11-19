{{--
    The page of its own that signs an agreement held seats ask, for a person who registers without
    signing in (App\Http\Controllers\Public\Events\ShowPurchaseAgreement), at the reading width in the
    public layout: the way back to the event, one line that says for whom it is signed, the whole text as
    plain text, one paragraph a line ($paragraphs), and at its foot the form: the name typed as it is
    signed and one button. For a child it says it is signed as their parent or guardian. It is a plain
    form, so it works with script off. Where it is signed already ($signed) it says so and draws no form.
    A refusal of the form is drawn above the name, in the server's words, with the name typed put back.
    The page is one element marked data-mh-modal-body, so that, opened from the event's panel over the
    calendar, public/assets/modal.js shows it in the panel's window, and signing, or the way back, draws
    the panel there again.
--}}
@use('App\Http\Controllers\Public\Events\SignPurchaseAgreement')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = SignPurchaseAgreement::FORM;
    $refusal = $faults->refusalFor($form);
@endphp
<x-layouts.public :title="$title" width="reading" :site-name="$organizationName">
    <section data-mh-modal-body data-mh-modal-title-id="purchaseAgreementTitle" aria-labelledby="purchaseAgreementTitle" data-testid="purchaseAgreementPage">
        <x-page-header :title="$title" :back="$back" :back-label="$backLabel" title-id="purchaseAgreementTitle" />
        @if ($signed)
            <div class="alert alert-success" role="status" data-testid="purchaseAgreementSigned">This is signed {{ $forWhom }}.</div>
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
                    @foreach ($paragraphs as $paragraph)
                        <p @class(['mb-0' => $loop->last])>{{ $paragraph }}</p>
                    @endforeach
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
                        @include('portal.shared.field', ['field' => 'nameAsSigned', 'name' => 'nameAsSigned', 'label' => 'Your name, as you sign it', 'autocomplete' => 'name', 'hint' => 'Typing your name and pressing Sign is your signature.'])
                        <button type="submit" class="btn btn-primary w-100" data-testid="purchaseAgreementSign">Sign</button>
                    </div>
                </form>
            @endif
        @endif
    </section>
</x-layouts.public>
