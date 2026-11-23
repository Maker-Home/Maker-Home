{{--
    The one step that makes a passkey or security key (App\Http\Controllers\Portal\Passkeys\BeginPasskey),
    a page of reading width that answers Add a passkey or security key on How you sign in. One form, marked
    for public/assets/passkey.js, holding the field Name, filled in already ($name: the short name of this
    browser, or what the person typed before a refused registration), and the options the server made for
    this address as it gave them. Pressing Create passkey asks the browser to make the passkey; the script
    writes what it made into the hidden answer field and sends the form, with the name, to be registered.
    Making one needs script: with script off the page says so, and the form sent empty is refused by the
    server. Cancel goes back to How you sign in.
--}}
<x-layouts.portal title="Add a passkey or security key" width="reading">
    <x-slot:scripts>
        <script src="/assets/passkey.js?v={{ (int) filemtime(public_path('assets/passkey.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Add a passkey or security key" />
    <section class="card" aria-label="Add a passkey or security key" data-testid="makePasskey">
        <div class="card-body">
            <form method="post" action="{{ route('portal.security.passkeys.register') }}" data-mh-passkey="create" data-mh-passkey-options="{{ $options }}">
                @csrf
                <input type="hidden" name="setUpId" value="{{ $setUpId }}">
                <div class="mb-3">
                    <label class="form-label" for="passkeyName">Name</label>
                    <input type="text" class="form-control" id="passkeyName" name="name" value="{{ $name }}" maxlength="{{ $longestName }}" autocomplete="off" aria-describedby="passkeyNameHint">
                    <div class="form-hint" id="passkeyNameHint">What you will call it, such as the phone or the key it is on.</div>
                </div>
                <p>Press Create passkey, then follow what your browser asks: use your phone's or computer's lock, or touch your security key. Do it within a few minutes.</p>
                <p>It works on this site only. You also get new recovery codes, and your old ones stop working.</p>
                @if ($numberAddress)
                    <p class="text-secondary" data-testid="passkeysNumberAddress">Passkeys do not work when a site is opened by its IP address, as now. Open the site by its name to add one.</p>
                @endif
                <noscript><p class="text-danger">Adding a passkey needs JavaScript. Enable it in this browser and try again.</p></noscript>
                <input type="hidden" name="answer" value="">
                <p class="text-danger" role="alert" data-mh-passkey-problem hidden></p>
                <button type="submit" class="btn btn-primary">Create passkey</button>
                <a class="btn btn-link" href="{{ route('portal.security.signIn') }}">Cancel</a>
            </form>
        </div>
    </section>
</x-layouts.portal>
