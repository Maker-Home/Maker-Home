{{--
    A person's new recovery codes (App\Http\Controllers\Portal\SecondFactors\ConfirmAuthenticatorSetUp,
    MakeRecoveryCodes): shown on this page, which answers the press that made them, and on no other. A
    confirm answered again with no codes shows none, and the lead says why. Done goes on to the page a
    sign-in kept while a set-up was due.
--}}
<x-layouts.portal :title="$title">
    <div class="page-header d-print-none">
        <h1 class="page-title">{{ $title }}</h1>
    </div>
    <section class="card" aria-labelledby="codesTitle">
        <div class="card-header"><h2 class="card-title" id="codesTitle">Your recovery codes</h2></div>
        <div class="card-body">
            <p>{{ $lead }}</p>
            @if ($codes !== [])
                <div class="alert alert-warning" role="status">Write these down or print them now, and keep them somewhere safe. They are shown this once and never again. Each one works once, in place of your second factor.</div>
                <ul class="list-unstyled font-monospace fs-3" data-testid="recoveryCodes">
                    @foreach ($codes as $code)
                        <li>{{ $code }}</li>
                    @endforeach
                </ul>
            @endif
            <div class="btn-list">
                <a class="btn btn-primary" href="{{ route('portal.secondFactors.done') }}" data-testid="secondFactorsDone">Done</a>
                <a class="btn btn-outline-secondary" href="{{ route('portal.secondFactors') }}">Back to second factors</a>
            </div>
        </div>
    </section>
</x-layouts.portal>
