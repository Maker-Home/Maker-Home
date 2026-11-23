{{--
    A passkey or security key just registered (App\Http\Controllers\Portal\Passkeys\RegisterPasskey): its
    name, the address it works at, and the person's new recovery codes, which are shown on this page and
    on no other. Its one button, Done, goes on to the page a sign-in kept while a set-up was due, or else
    back to How you sign in (App\Http\Controllers\Portal\SecondFactors\FinishSecondFactors).
--}}
<x-layouts.portal title="The passkey was added" width="reading">
    <x-page-header title="The passkey was added" />
    <section class="card" aria-labelledby="madePasskeyTitle" data-testid="passkeyAdded">
        <div class="card-header"><h2 class="card-title" id="madePasskeyTitle">{{ $registered->passkey->name }}</h2></div>
        <div class="card-body">
            <p>It works on this site, {{ $registered->passkey->origin }}, and nowhere else.</p>
            <div class="alert alert-warning" role="status">These are your new recovery codes. Any codes you had before no longer work. Write them down or print them now and keep them somewhere safe: they are shown this once and never again. Each one signs you in once in place of your passkey.</div>
            <ul class="list-unstyled font-monospace mb-3" data-testid="recoveryCodes">
                @foreach ($registered->recoveryCodes as $recoveryCode)
                    <li>{{ $recoveryCode }}</li>
                @endforeach
            </ul>
            <a class="btn btn-primary" href="{{ route('portal.secondFactors.done') }}" data-testid="secondFactorsDone">Done</a>
        </div>
    </section>
</x-layouts.portal>
