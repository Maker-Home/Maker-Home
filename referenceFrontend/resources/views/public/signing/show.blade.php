{{--
    The page a code or a link to sign the waiver opens on the person's own phone
    (App\Http\Controllers\Public\Signing\ShowSignatureRequest), one column at the reading width: the
    agreement's name, and under it whom it is for with the class and its day. Under that, the part each
    Sign redraws in place (ShowSignatureRequest::PART): what the last press left ($done, with the success
    look; a refusal of a form no longer drawn, $topRefusal), for a person under 18 the line that both they
    and a parent or guardian sign ($minor) and, on a fresh load, each part signed already ($signedParts), then the whole text once as plain text, one paragraph a line
    ($paragraphs), and a form for each part still to sign ($parts, in order): for a person under 18 under
    its own heading, "{name} signs" or "A parent or guardian signs". Each form has the required box, the
    full legal name, and Sign, and carries the agreement and the version drawn ($signForm), whose part it
    signs, and its own idempotency key. A refusal of a form is drawn inside it in the server's words, and
    the box or the name left empty at that field, with the name typed put back. A request signed already,
    or one that no longer works ($state), says so and draws no form. The page is a link's landing: with
    script off each form is an ordinary form and the page is drawn whole.
--}}
@use('App\Http\Controllers\Public\Signing\ShowSignatureRequest')
@use('App\Http\Controllers\Public\Signing\SignSignatureRequest')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Portal\AgreementTick')
<x-layouts.public :title="$heading['title']" width="reading">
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
                        @foreach ($paragraphs as $paragraph)
                            <p @class(['mb-0' => $loop->last])>{{ $paragraph }}</p>
                        @endforeach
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
                            <input type="hidden" name="{{ SignSignatureRequest::KEY_FIELD }}" value="{{ $signForm['agreementKey'] }}">
                            <input type="hidden" name="{{ SignSignatureRequest::VERSION_FIELD }}" value="{{ $signForm['versionNumber'] }}">
                            <input type="hidden" name="{{ SignSignatureRequest::SIGNER_FIELD }}" value="{{ $part['signer'] }}">
                            @if ($refusal !== null && ! ShowSignatureRequest::atFieldsAlone($refusal))
                                <div data-testid="signingFormRefused"><x-refusal :refusal="$refusal->withoutFields([AgreementTick::FIELD, SignSignatureRequest::NAME_FIELD])" /></div>
                            @endif
                            @include('portal.shared.agreeBox', ['agreeLabel' => ShowSignatureRequest::AGREE])
                            @include('portal.shared.field', ['field' => SignSignatureRequest::NAME_FIELD, 'name' => SignSignatureRequest::NAME_FIELD, 'label' => $part['label'], 'autocomplete' => 'name'])
                            <button type="submit" class="btn btn-primary w-100" data-testid="signingButton">Sign</button>
                        </div>
                    </form>
                @endforeach
            @endif
        </div>
    </section>
</x-layouts.public>
