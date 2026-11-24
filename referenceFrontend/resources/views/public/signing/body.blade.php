{{--
    The signing page's own content, the one view of it, on the person's own phone (public.signing.show)
    and at a check-in tablet (hardware.tablet.signing), each in its own frame
    (App\Http\Controllers\Public\Signing\ShowSignatureRequest, SigningPlace). What it draws is said in
    public/signing/show.blade.php. Where $textLinks is false, as at a tablet, a link in the text is drawn
    as its text alone; $nameAutocomplete says how the browser may fill the name, `off` at a tablet, so a
    device people share offers no name typed before.
--}}
@use('App\Http\Controllers\Public\Signing\ShowSignatureRequest')
@use('App\Http\Controllers\Public\Signing\SignSignatureRequest')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Portal\AgreementTick')
<section aria-labelledby="signingTitle" data-testid="signingPage">
    <x-page-header :title="$heading['title']" title-id="signingTitle">{{ $heading['for'] ?? '' }}</x-page-header>
    <div id="signingBody" data-mh-part>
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
        @if ($parts !== [] && $signForm !== null)
            @if ($minor)
                <p data-testid="signingMinor">{{ ShowSignatureRequest::minorLine($heading['forName'] ?? '') }}</p>
            @endif
            @foreach ($signedParts as $signedPart)
                <p class="text-success" data-testid="signingPartSigned">{{ $signedPart }}</p>
            @endforeach
            <section class="card mb-3" aria-label="{{ $heading['title'] }}" data-testid="signingText">
                <div class="card-body">
                    <x-version-body :body="$text" :links="$textLinks" />
                </div>
            </section>
            @foreach ($parts as $part)
                @php
                    $form = $part['form'];
                    $refusal = $faults->refusalFor($form);
                @endphp
                <form method="post" action="{{ $signForm['action'] }}" @class(['card', 'mb-3' => ! $loop->last]) data-testid="signingForm"
                      data-signer="{{ $part['signer'] }}" data-mh-target="{{ \App\Http\Controllers\Public\Signing\ShowSignatureRequest::PART }}"
                      @if ($part['title'] !== null) aria-labelledby="{{ $form }}-title" @endif>
                    <div class="card-body">
                        @if ($part['title'] !== null)
                            <h2 class="card-title" id="{{ $form }}-title" data-testid="signingPartTitle">{{ $part['title'] }}</h2>
                        @endif
                        @csrf
                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $part['key'] }}">
                        <input type="hidden" name="{{ SignSignatureRequest::KEY_FIELD }}" value="{{ $signForm['documentId'] }}">
                        <input type="hidden" name="{{ SignSignatureRequest::VERSION_FIELD }}" value="{{ $signForm['versionNumber'] }}">
                        <input type="hidden" name="{{ SignSignatureRequest::SIGNER_FIELD }}" value="{{ $part['signer'] }}">
                        @if ($refusal !== null && ! ShowSignatureRequest::atFieldsAlone($refusal))
                            <div data-testid="signingFormRefused"><x-refusal :refusal="$refusal->withoutFields([AgreementTick::FIELD, SignSignatureRequest::NAME_FIELD])" /></div>
                        @endif
                        @include('portal.shared.agreeBox', ['agreeLabel' => ShowSignatureRequest::AGREE])
                        @include('portal.shared.field', ['field' => SignSignatureRequest::NAME_FIELD, 'name' => SignSignatureRequest::NAME_FIELD, 'label' => $part['label'], 'autocomplete' => $nameAutocomplete])
                        <button type="submit" class="btn btn-primary w-100" data-testid="signingButton">Sign</button>
                    </div>
                </form>
            @endforeach
        @endif
    </div>
</section>
