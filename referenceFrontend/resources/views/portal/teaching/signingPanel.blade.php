{{--
    The code to sign the waiver on a roster (App\Services\Portal\TeachingSignatureRequests, AGR-6), on the
    teaching card under the walk-in and on the admin's attendance page above the roster: the hidden forms
    New code (#signingNewCode, a POST of `delivery` `code` with its key, for the person the code is for)
    and Close (#signingClose) send, each naming the parts of the page its answer redraws
    (App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER, which the teaching card and the
    admin's attendance page both draw), then #signingPanel, which carries the encoder's address for
    public/assets/portal/walkIn.js, and holds the kit's code panel (<x-code-panel>) of the code kept, with
    the code to sign's own lines: open, marked to be scrolled to and focused when a press first draws it
    (data-mh-reveal), with the address the code opens held for the script to draw as a QR code, or "Turn
    on scripts to show the code." with script off, and, hidden, "The code could not be drawn. Reload the
    page."; signed; or ended. With no code kept the panel is empty. The page draws it inside a part that
    reads itself again while a code or a link is open.
--}}
@use('App\Services\Portal\TeachingSignatureRequests')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Portal\PortalShell')
<div id="signingForms" hidden>
    @if ($signing['newCode'] !== null)
        <form method="post" action="{{ $signing['newCode']['action'] }}" id="{{ TeachingSignatureRequests::NEW_CODE_FORM }}" data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER }}">
            @csrf
            <input type="hidden" name="{{ TeachingSignatureRequests::DELIVERY }}" value="code">
            @if ($signing['newCode']['key'] !== '')
                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $signing['newCode']['key'] }}">
            @endif
        </form>
    @endif
    <form method="post" action="{{ $signing['close'] }}" id="{{ TeachingSignatureRequests::CLOSE_FORM }}" data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER }}">
        @csrf
        @method('DELETE')
    </form>
</div>
<div id="signingPanel"
     data-mh-walk-in-encoder="/{{ PortalShell::ENCODER }}?v={{ (int) filemtime(public_path(PortalShell::ENCODER)) }}"@isset($class) class="{{ $class }}"@endisset>
    @if ($signing['panel'] !== null)
        <x-code-panel testid="signingCodePanel" :state="$signing['panel']['state']" :name="$signing['panel']['name']"
                      :steps="TeachingSignatureRequests::steps($signing['panel']['name'], $signing['panel']['minutes'])"
                      :used="TeachingSignatureRequests::usedWords($signing['panel']['name'])" :ended="TeachingSignatureRequests::endedWords($signing['panel']['name'])"
                      :new-code-form="$signing['newCode'] !== null ? TeachingSignatureRequests::NEW_CODE_FORM : null" :close-form="TeachingSignatureRequests::CLOSE_FORM"
                      id="signingCodePanel" :data-mh-reveal="$signing['panel']['state'] === \App\Enums\CodePanelState::Open">
            @if ($signing['panel']['address'] !== null)
                <span data-mh-walk-in-code="{{ $signing['panel']['address'] }}"></span>
                <span data-mh-walk-in-failed data-testid="signingCodeFailed" hidden>The code could not be drawn. Reload the page.</span>
                <noscript>Turn on scripts to show the code.</noscript>
            @endif
        </x-code-panel>
    @endif
</div>
