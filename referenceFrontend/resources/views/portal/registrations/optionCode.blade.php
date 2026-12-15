{{--
    The code a person scans to pay for a dearer option on their own phone
    (App\Http\Controllers\Portal\Registrations\ShowOptionPaymentCode, EVT-44, W-134), as a session walk-in
    pays (EVT-40): what to do ($words), then the kit's code panel holding the address the code opens
    ($address), which public/assets/portal/walkIn.js draws as a QR code, or "Turn on scripts to show the
    code." with script off, and Done back to the page the change was made from ($back).
--}}
@use('App\Support\Portal\PortalShell')
<x-layouts.portal :title="$title" width="reading">
    <x-slot:scripts>
        <script src="/assets/portal/walkIn.js?v={{ (int) filemtime(public_path('assets/portal/walkIn.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="$title" />
    <x-card :title="$title" id="optionCodeTitle" testid="optionCode">
        <p data-testid="optionCodeWords">{{ $words }}</p>
        <div id="walkInPanel" data-mh-walk-in data-mh-walk-in-encoder="/{{ PortalShell::ENCODER }}?v={{ (int) filemtime(public_path(PortalShell::ENCODER)) }}">
            <span data-mh-walk-in-code="{{ $address }}" data-testid="optionCodeAddress"></span>
            <span data-mh-walk-in-failed hidden>The code could not be drawn. Reload the page.</span>
            <noscript>Turn on scripts to show the code.</noscript>
        </div>
        <x-button variant="primary" class="mt-3" :href="$back" testid="optionCodeDone">Done</x-button>
    </x-card>
</x-layouts.portal>
