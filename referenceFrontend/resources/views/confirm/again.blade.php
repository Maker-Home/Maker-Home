{{--
    /confirm/again with nothing to carry on (App\Http\Controllers\Reauthentication\ResumeAfterSignIn): nothing
    was kept across the new sign-in for this person, or the API refused to begin the reauthentication again, in its
    own words. It is drawn in the face the kept form belonged to, with that face's way home.
--}}
<x-layouts.face :face="$face" title="Confirm it is you">
    <div class="page-header d-print-none">
        <h1 class="page-title">{{ $refusal === null ? 'Nothing waits' : 'Confirm it is you' }}</h1>
    </div>
    <div class="card" data-testid="confirmAgain">
        <div class="card-body">
            @if ($refusal === null)
                <p>Nothing you asked before signing in again still waits. It may have run out. Start again from the page you were on.</p>
            @else
                <x-refusal :refusal="$refusal" />
            @endif
            <a class="btn btn-secondary" href="{{ route($face->homeRoute()) }}">{{ $face->homeLabel() }}</a>
        </div>
    </div>
</x-layouts.face>
