{{-- A sign-out whose sign-in session could not be ended: what that leaves, and the way to the sign-in pages' own sign-out (App\Http\Controllers\SignIn\ShowSignOutNotFinished). --}}
<x-layouts.public title="Sign out">
    <div class="page-header d-print-none">
        <h1 class="page-title">Sign out</h1>
    </div>
    <div class="alert alert-warning" role="alert" data-testid="signOutNotFinished">
        You are signed out of this site, but the member system could not be told just now, so this browser may still be signed in there.
        On a computer others use, sign out there too.
    </div>
    <a class="btn btn-primary" href="{{ $serverSignOut }}" data-testid="serverSignOut">Sign out of the member system</a>
</x-layouts.public>
