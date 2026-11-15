{{--
    The page that makes a passkey or security key (App\Http\Controllers\Portal\Passkeys\BeginPasskey): one
    form, marked for public/assets/passkey.js, holding the options the server made for this address as it
    gave them. Pressing the button asks the browser to make the passkey; the script writes what it made
    into the hidden answer field and sends the form, with the name, to be registered. Making one needs
    script: with script off the page says so, and the form sent empty is refused by the server.
--}}
<x-layouts.portal title="Make the passkey">
    <x-slot:scripts>
        <script src="/assets/passkey.js?v={{ (int) filemtime(public_path('assets/passkey.js')) }}" defer></script>
    </x-slot:scripts>
    <div class="page-header d-print-none">
        <h1 class="page-title">Make the passkey</h1>
    </div>
    <section class="card" aria-labelledby="makePasskeyTitle" data-testid="makePasskey">
        <div class="card-header"><h2 class="card-title" id="makePasskeyTitle">{{ $name === '' ? 'A new passkey or security key' : $name }}</h2></div>
        <div class="card-body">
            <p>Press the button, then follow what your browser asks: use your phone's or computer's lock, or touch your security key. Do it within a few minutes.</p>
            @if ($numberAddress)
                <p class="text-secondary" data-testid="passkeysNumberAddress">Browsers refuse passkeys at an address that is a number, as this one is. Open these pages by their name to add one.</p>
            @endif
            <noscript><p class="text-danger">Making a passkey needs script in this browser. Switch it on and add the passkey again.</p></noscript>
            <form method="post" action="{{ route('portal.security.passkeys.register') }}" data-mh-passkey="create" data-mh-passkey-options="{{ $options }}">
                @csrf
                <input type="hidden" name="setUpId" value="{{ $setUpId }}">
                <input type="hidden" name="name" value="{{ $name }}">
                <input type="hidden" name="answer" value="">
                <p class="text-danger" role="alert" data-mh-passkey-problem hidden></p>
                <button type="submit" class="btn btn-primary">Make the passkey</button>
                <a class="btn btn-link" href="{{ route('portal.security.passkeys') }}">Cancel</a>
            </form>
        </div>
    </section>
</x-layouts.portal>
