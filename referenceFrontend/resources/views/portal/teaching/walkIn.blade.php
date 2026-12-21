{{--
    The session walk-in on the teaching card (App\Http\Controllers\Portal\Teaching\ShowWalkIn, EVT-40, POR-12),
    which the card's Walk-in, and Add a walk-in under a scan's answer, open in the kit's modal; a page of its own
    with script off. The title, "Walk-in", and under it the class ($line). Then the walk-in's code panel
    (<x-code-panel>, #walkInCodePanel, in #walkInPanel, which carries the encoder's address) of the newest code
    ($walkIn['panel']): open, with the address the code opens held for public/assets/portal/walkIn.js, which the
    card loads, to draw as a QR code, or "Turn on scripts to show the code." with script off, and, hidden, "The
    code could not be drawn. Reload the page.", which the script shows where the encoder cannot load, with its
    steps, New code and Close; paying, with Add another walk-in; used, naming everyone on the roster by it
    (TeachingWalkIns::usedWords()), with Add another walk-in; or ended, with New code. New code and Add another
    walk-in send the hidden form #walkInNewCode, whose answer is this page again, drawn in the same dialog
    (data-mh-modal-stays); Close sends #walkInClose, which forgets the code and closes the modal. A refusal of a
    code in the server's words stands over the panel ($walkIn['refusal']), and where the person may not make a
    code ($walkIn['offered'] false) the page says so. Close of the box, back to the card ($back), keeps the code;
    either way the card's parts its opener names are redrawn when the modal closes (data-mh-modal-changes), and
    the card's line of people paying with them.
--}}
@use('App\Enums\CodePanelState')
@use('App\Services\Portal\TeachingWalkIns')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Portal\PortalShell')
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" :back="$back" read-only changes id="walkIn" testid="walkIn" :refusal="$walkIn['refusal']">
        <x-slot:line>{{ $line }}</x-slot:line>
        @if (! $walkIn['offered'])
            <p class="mb-0" data-testid="walkInNotOffered">{{ TeachingWalkIns::NOT_OFFERED }}</p>
        @else
            <div id="walkInForms" hidden>
                <form method="post" action="{{ $walkIn['make']['action'] }}" id="{{ TeachingWalkIns::NEW_CODE_FORM }}">
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $walkIn['make']['key'] }}">
                </form>
                <form method="post" action="{{ $walkIn['close'] }}" id="{{ TeachingWalkIns::CLOSE_FORM }}">
                    @csrf
                    @method('DELETE')
                </form>
            </div>
            <div id="walkInPanel" data-mh-walk-in
                 data-mh-walk-in-encoder="/{{ PortalShell::ENCODER }}?v={{ (int) filemtime(public_path(PortalShell::ENCODER)) }}">
                @if ($walkIn['panel'] !== null)
                    <x-code-panel :state="$walkIn['panel']['state']" :used="TeachingWalkIns::usedWords($walkIn['panel']['names'])" :new-code-form="TeachingWalkIns::NEW_CODE_FORM"
                                  :close-form="TeachingWalkIns::CLOSE_FORM" :let-in-form="TeachingWalkIns::NEW_CODE_FORM"
                                  id="walkInCodePanel" :data-mh-reveal="$walkIn['panel']['state'] === CodePanelState::Open">
                        @if ($walkIn['panel']['address'] !== null)
                            <span data-mh-walk-in-code="{{ $walkIn['panel']['address'] }}"></span>
                            <span data-mh-walk-in-failed data-testid="walkInCodeFailed" hidden>The code could not be drawn. Reload the page.</span>
                            <noscript>Turn on scripts to show the code.</noscript>
                        @endif
                    </x-code-panel>
                @endif
            </div>
        @endif
    </x-modal-page>
</x-layouts.portal>
