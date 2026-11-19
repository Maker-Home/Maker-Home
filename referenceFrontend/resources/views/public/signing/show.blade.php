{{--
    The page a code or a link to sign the waiver opens on the person's own phone
    (App\Http\Controllers\Public\Signing\ShowSignatureRequest), one column at the reading width: the
    agreement's name, under it whom it is for with the class and its day, and where a parent or guardian
    signs, a line that says so ($guardian). Then the whole text as plain text, one paragraph a line
    ($paragraphs), and the form ($signForm): the required box, the full legal name, and Sign, carrying the
    agreement and the version drawn and the form's idempotency key. It is a plain form, so it works with
    script off. A request signed already, or one that no longer works ($state), says so and draws no form;
    straight after signing ($done) the page says it is signed, with the success look. A refusal of the
    press is drawn at the top in the server's words ($topRefusal), and the box or the name left empty at
    that field, with the name typed put back.
--}}
@use('App\Http\Controllers\Public\Signing\ShowSignatureRequest')
@use('App\Http\Controllers\Public\Signing\SignSignatureRequest')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = SignSignatureRequest::FORM;
@endphp
<x-layouts.public :title="$heading['title']" width="reading">
    <section aria-labelledby="signingTitle" data-testid="signingPage">
        <x-page-header :title="$heading['title']" title-id="signingTitle">{{ $heading['for'] ?? '' }}</x-page-header>
        @if ($guardian && $signForm !== null)
            <p data-testid="signingGuardian">A parent or guardian signs for {{ $heading['forName'] ?? '' }}.</p>
        @endif
        @if ($done !== null)
            <div class="alert alert-success" role="status" data-testid="signingDone">{{ $done }}</div>
        @endif
        @if ($topRefusal !== null)
            <div data-testid="signingRefused"><x-refusal :refusal="$topRefusal" /></div>
        @endif
        @if ($readRefusal !== null)
            <div data-testid="signingReadRefused"><x-refusal :refusal="$readRefusal" /></div>
        @endif
        @if ($state !== null)
            <p data-testid="signingState">{{ $state }}</p>
        @endif
        @if ($signForm !== null)
            <section class="card mb-3" aria-label="{{ $heading['title'] }}" data-testid="signingText">
                <div class="card-body">
                    @foreach ($paragraphs as $paragraph)
                        <p @class(['mb-0' => $loop->last])>{{ $paragraph }}</p>
                    @endforeach
                </div>
            </section>
            <form method="post" action="{{ $signForm['action'] }}" class="card" data-testid="signingForm" data-mh-page>
                <div class="card-body">
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $signForm['key'] }}">
                    <input type="hidden" name="{{ SignSignatureRequest::KEY_FIELD }}" value="{{ $signForm['agreementKey'] }}">
                    <input type="hidden" name="{{ SignSignatureRequest::VERSION_FIELD }}" value="{{ $signForm['versionNumber'] }}">
                    @include('portal.shared.agreeBox', ['agreeLabel' => ShowSignatureRequest::AGREE])
                    @include('portal.shared.field', ['field' => SignSignatureRequest::NAME_FIELD, 'name' => SignSignatureRequest::NAME_FIELD, 'label' => $guardian ? ShowSignatureRequest::GUARDIAN_NAME_LABEL : ShowSignatureRequest::NAME_LABEL, 'autocomplete' => 'name'])
                    <button type="submit" class="btn btn-primary w-100" data-testid="signingButton">Sign</button>
                </div>
            </form>
        @endif
    </section>
</x-layouts.public>
