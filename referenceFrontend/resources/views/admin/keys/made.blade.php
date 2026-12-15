{{--
    A key just made or replaced (App\Http\Controllers\Admin\Keys\MakeIntegrationKey and
    ReplaceIntegrationKey, and on the Hardware page App\Http\Controllers\Admin\Hardware\SetUpHardwareKey and
    ReplaceHardwareKey), headed $heading: its value as text, the server's address as text, the fingerprint of
    the server's certificate as text where the server gives one (a self-signed certificate, which the device
    pins), and the QR code the server drew, which holds the key, one space and the server's address, and one
    more space and the fingerprint where there is one, drawn large to be held up to a device's scanner at
    arm's length. They are shown on this page and on no other, and nothing keeps
    them. This is always a whole page, the answer to the press that sent the form, never stored
    (App\Http\Middleware\MarkCacheControl), and never a modal's page: it holds no part a modal could take,
    so it cannot be opened again. $fromHardware, the address of the piece of hardware's page where the key is
    a piece's, leads back there; null leads to the key. $again, where reloading the page would send the press
    again and make another key, says so beside "shown once"; null where it is not given.

    For a piece of hardware it also offers the Wi-Fi network's name, security and password
    (HW-4), typed into fields that belong to no form: public/assets/wifiCode.js draws the QR code again with
    the network in it as they are typed. They are sent nowhere and kept nowhere.

    $type is the piece's type, and says how it takes its key (HW-4), in its type's words
    (App\Support\Admin\HardwareWords::keyWay); absent or null for a key of no hardware. A type whose key is
    sent draws no QR code and no Wi-Fi: the key went to the piece, and the page says whether the piece took
    it, in the server's words where it did not, with the key as text still shown once. A type whose key is
    typed into its program on the server host draws no QR code and no Wi-Fi either, and shows the command
    that takes it, beside the key, the server's address and the fingerprint, where there is one, to type after it.
--}}
@php($type = $type ?? null)
@php($sent = $type !== null && \App\Support\Admin\HardwareWords::typeSendsKey($type))
@php($typed = \App\Support\Admin\HardwareWords::typeTypesKey($type))
@php($command = \App\Support\Admin\HardwareWords::setUpCommand($type))
<x-layouts.admin :title="$heading" width="reading">
    @if ($fromHardware !== null && ! $sent && ! $typed)
        <x-slot:scripts>
            <script src="/assets/wifiCode.js?v={{ (int) filemtime(public_path('assets/wifiCode.js')) }}" defer></script>
        </x-slot:scripts>
    @endif
    <x-page-header :title="$heading">{{ $made->integrationKey->name }}</x-page-header>
    <section class="card" aria-labelledby="secretTitle" data-testid="shownOnce">
        <div class="card-header"><h2 class="card-title" id="secretTitle">Copy the key now</h2></div>
        <div class="card-body">
            <x-alert tone="warning">It is shown this once and never again.@if ($again !== null) {{ $again }}@endif</x-alert>
            @if ($sent)
                @if ($made->send?->taken === true)
                    <x-alert tone="success" data-testid="keySendTaken">The key was sent, and the reader took it.</x-alert>
                @elseif ($made->send !== null)
                    <x-alert tone="danger" data-testid="keySendRefused">{{ $made->send->message }} The key was made and kept: Replace key on the hardware's page sends a new one.</x-alert>
                @endif
            @elseif ($typed)
                <p class="mb-3" data-testid="keyWay">{{ \App\Support\Admin\HardwareWords::keyWay($type, $made->serverCertificateFingerprint !== null) }}</p>
            @else
                <p class="mb-2" data-testid="keyWay">{{ \App\Support\Admin\HardwareWords::keyWay($type, $made->serverCertificateFingerprint !== null) }}</p>
                <p><img class="mh-set-up-qr" src="data:image/svg+xml;base64,{{ base64_encode($made->qrCode) }}" alt="The key and the server's address, with the certificate fingerprint where there is one, as a QR code to hold up to the device's scanner" data-testid="keyQr"></p>
            @endif
            @if ($command !== null)
                <div class="mb-3">
                    <label class="form-label" for="setUpCommand">The command</label>
                    <input type="text" class="form-control font-monospace" id="setUpCommand" value="{{ $command }}" readonly autocomplete="off" spellcheck="false" data-testid="setUpCommand">
                </div>
            @endif
            <div class="mb-3">
                <label class="form-label" for="shownKey">The key</label>
                <input type="text" class="form-control font-monospace" id="shownKey" value="{{ $made->key }}" readonly autocomplete="off" spellcheck="false" data-testid="shownKey">
            </div>
            <label class="form-label" for="serverUrl">Server address</label>
            <input type="text" class="form-control font-monospace" id="serverUrl" value="{{ $made->serverUrl }}" readonly autocomplete="off" spellcheck="false" data-testid="serverUrl">
            @if ($made->serverCertificateFingerprint !== null)
                <div class="mt-3">
                    <label class="form-label" for="serverCertificateFingerprint">Server certificate fingerprint</label>
                    <input type="text" class="form-control font-monospace" id="serverCertificateFingerprint" value="{{ $made->serverCertificateFingerprint }}" readonly autocomplete="off" spellcheck="false" aria-describedby="serverCertificateFingerprintHint" data-testid="serverCertificateFingerprint">
                    <div class="form-hint" id="serverCertificateFingerprintHint">The device pins this certificate. Scanning the code, or typing the line, carries it.</div>
                </div>
            @endif
            @if ($fromHardware !== null && ! $sent && ! $typed)
                <div class="mt-4" data-mh-wifi data-testid="wifi">
                    <h3 class="h4">Wi-Fi</h3>
                    <p class="form-hint">For a device with no keyboard. Type the network and the code above is drawn again with it, so one scan sets the key, the server and the network. Leave it blank and the device keeps the network it has. It is not sent to the server or kept.</p>
                    <div class="mb-3">
                        <label class="form-label" for="wifiName">Network name</label>
                        <input type="text" class="form-control" id="wifiName" autocomplete="off" autocapitalize="off" spellcheck="false" data-mh-wifi-name data-testid="wifiName">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="wifiSecurity">Security</label>
                        <select class="form-select" id="wifiSecurity" data-mh-wifi-security data-testid="wifiSecurity">
                            <option value="WPA" selected>WPA or WPA2</option>
                            <option value="WEP">WEP</option>
                            <option value="nopass">None</option>
                        </select>
                    </div>
                    <div class="mb-3" data-mh-wifi-password-row>
                        <label class="form-label" for="wifiPassword">Password</label>
                        <input type="text" class="form-control" id="wifiPassword" autocomplete="off" autocapitalize="off" spellcheck="false" data-mh-wifi-password data-testid="wifiPassword">
                    </div>
                </div>
            @endif
        </div>
        <div class="card-footer">
            @if ($fromHardware !== null)
                <x-button variant="primary" :href="$fromHardware">Back to the hardware</x-button>
            @else
                <x-button variant="primary" :href="route('admin.keys.show', ['integrationKeyId' => $made->integrationKey->id])">Go to the key</x-button>
            @endif
        </div>
    </section>
</x-layouts.admin>
