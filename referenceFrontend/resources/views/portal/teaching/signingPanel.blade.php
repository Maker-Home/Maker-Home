{{--
    The code to sign (App\Services\Portal\TeachingSignatureRequests, AGR-6), on the page of one person's
    code that Show code on a roster opens in the modal (portal.teaching.signingCode): #signingPanel, which
    carries the encoder's address for
    public/assets/portal/walkIn.js, and holds the kit's code panel (<x-code-panel>) of the code kept, with
    the code to sign's own lines: open, marked to be scrolled to and focused when a press first draws it
    (data-mh-reveal), with the address the code opens held for the script to draw as a QR code, or "Turn
    on scripts to show the code." with script off, and, hidden, "The code could not be drawn. Reload the
    page."; signed; or ended, each with New code where it is given. With no code kept the panel is empty.

    Its buttons send the hidden forms New code (#signingNewCode, a POST of `delivery` `code` with its key, for
    the person the code is for) and Close (#signingClose), which the code's page draws inside its modal's
    body, where their answers come back to it.

    Onboarding's page of a person draws it too (App\Services\Portal\OnboardingSignatureRequests), giving
    its own: $target, the parts New code and Close redraw there
    (App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::CODE_AND_STEPS), which the page draws it
    inside, and with which this draws the forms itself, naming those parts; $words, the panel's lines (`steps`,
    `used`, `ended`); and `fields` on New code, what it sends beside the delivery and the key.
--}}
@use('App\Services\Portal\TeachingSignatureRequests')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Portal\PortalShell')
@php
    $target ??= null;
    $words ??= null;
@endphp
@if ($target === \App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::CODE_AND_STEPS)
    <div id="signingForms" hidden>
        @if ($signing['newCode'] !== null)
            <form method="post" action="{{ $signing['newCode']['action'] }}" id="{{ TeachingSignatureRequests::NEW_CODE_FORM }}" data-mh-target="{{ \App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::CODE_AND_STEPS }}">
                @csrf
                <input type="hidden" name="{{ TeachingSignatureRequests::DELIVERY }}" value="code">
                @if ($signing['newCode']['key'] !== '')
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $signing['newCode']['key'] }}">
                @endif
                @foreach ($signing['newCode']['fields'] ?? [] as $field => $value)
                    <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                @endforeach
            </form>
        @endif
        <form method="post" action="{{ $signing['close'] }}" id="{{ TeachingSignatureRequests::CLOSE_FORM }}" data-mh-target="{{ \App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::CODE_AND_STEPS }}">
            @csrf
            @method('DELETE')
        </form>
    </div>
@endif
<div id="signingPanel"
     data-mh-walk-in-encoder="/{{ PortalShell::ENCODER }}?v={{ (int) filemtime(public_path(PortalShell::ENCODER)) }}"@isset($class) class="{{ $class }}"@endisset>
    @if ($signing['panel'] !== null)
        <x-code-panel testid="signingCodePanel" :state="$signing['panel']['state']" :name="$signing['panel']['name']"
                      :steps="$words['steps'] ?? TeachingSignatureRequests::steps($signing['panel']['name'], $signing['panel']['minutes'], $signing['panel']['title'] ?? null)"
                      :used="$words['used'] ?? TeachingSignatureRequests::usedWords($signing['panel']['name'])" :ended="$words['ended'] ?? TeachingSignatureRequests::endedWords($signing['panel']['name'])"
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
