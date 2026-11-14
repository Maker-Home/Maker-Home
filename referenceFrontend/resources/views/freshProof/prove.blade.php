{{--
    The page a form or a page that waits leads to (App\Http\Controllers\FreshProof\ShowFreshProof): a link
    to the server's page. For a fresh proof that page says in the server's own words what is about to be
    done; for the second factor again, giving it brings the role's powers back.
    It is drawn in the layout of the face the waiting form or page belongs to (App\Support\Admin\Face).
--}}
@php($secondFactor = $pending->kind === \App\Support\Admin\ProofKind::SecondFactor)
<x-layouts.face :face="\App\Support\Admin\Face::of($pending->path)" :title="$secondFactor ? 'Give your second factor' : 'Prove it is you'">
    <div class="page-header d-print-none">
        <h1 class="page-title">{{ $secondFactor ? 'Give your second factor' : 'Prove it is you' }}</h1>
    </div>
    <div class="card" data-testid="giveProof" data-kind="{{ $pending->kind->value }}">
        <div class="card-body">
            @if ($secondFactor)
                <p>Your role's powers have lapsed after a while without use. Give your second factor on the sign-in page to bring them back. You come back here to carry on.</p>
                <a class="btn btn-primary" href="{{ $pending->proofAddress }}">Give your second factor</a>
            @else
                <p>This action asks you to prove it is you again, for this one time. The sign-in page says what is about to be done. You come back here to finish.</p>
                <a class="btn btn-primary" href="{{ $pending->proofAddress }}">Prove it is you</a>
            @endif
        </div>
    </div>
</x-layouts.face>
