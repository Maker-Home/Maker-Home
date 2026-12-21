{{--
    One person's code to sign (App\Services\Portal\SigningCodePage, POR-12, AGR-6), which Show code on their row
    or their sheet opens in the kit's modal over the teaching card or the admin's attendance page; a page of its
    own with script off, in the layout of the roster it was opened from ($layout). The title says whom it is for
    ($title), the line under it the class ($line). Then the code ($code): the hidden forms New code
    (#signingNewCode, a POST of `delivery` `code` with its key and the document it asks) and Close
    (#signingClose) send, and the code panel of the code to sign (portal.teaching.signingPanel), open with the QR code public/assets/portal/walkIn.js draws, signed, or ended,
    with New code while the person still waits; a refusal of the code made or of New code in the server's words,
    drawn where the focus goes; "{name} has nothing left to sign." where nothing is left and no code is kept; and
    the kit's sentence where the person may not ask a code. Where the roster cannot be read ($readRefused) the
    server's words stand in the code's place. Close, back to the roster ($back), the box's own. The page stays in
    the modal (data-mh-modal-stays), so New code is drawn in the same dialog, and the parts its opener names are
    redrawn when it closes (data-mh-modal-changes): the person moves to Here once they signed.
--}}
@use('App\Services\Portal\TeachingSignatureRequests')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Kit\NoPermission')
<x-dynamic-component :component="$layout" :title="$title" width="reading">
    <x-modal-page :title="$title" :back="$back" read-only changes id="signingCode" testid="signingCode" :refusal="$code['refusal'] ?? null">
        <x-slot:line>{{ $line }}</x-slot:line>
        @if ($readRefused !== null)
            <div data-testid="signingCodeRefused"><x-refusal :refusal="$readRefused" /></div>
        @elseif ($code['panel'] !== null)
            <div id="signingForms" hidden>
                @if ($code['newCode'] !== null)
                    <form method="post" action="{{ $code['newCode']['action'] }}" id="{{ TeachingSignatureRequests::NEW_CODE_FORM }}">
                        @csrf
                        <input type="hidden" name="{{ TeachingSignatureRequests::DELIVERY }}" value="code">
                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $code['newCode']['key'] }}">
                        @foreach ($code['newCode']['fields'] as $field => $value)
                            <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                        @endforeach
                    </form>
                @endif
                <form method="post" action="{{ $code['close'] }}" id="{{ TeachingSignatureRequests::CLOSE_FORM }}">
                    @csrf
                    @method('DELETE')
                </form>
            </div>
            @include('portal.teaching.signingPanel', ['signing' => $code, 'words' => $code['words']])
        @elseif ($code['nothingLeft'])
            <x-empty icon="circle-check" testid="signingNothingLeft">{{ $name }} has nothing left to sign.</x-empty>
        @elseif ($code['notPermitted'])
            <p class="mb-0" data-testid="signingNotPermitted">{{ NoPermission::WORDS }}</p>
        @endif
    </x-modal-page>
</x-dynamic-component>
