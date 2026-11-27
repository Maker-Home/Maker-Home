{{-- A sign-out the server could not be told of: what that leaves, and what to do (App\Http\Controllers\SignIn\ShowSignOutNotFinished). --}}
<x-layouts.public title="Sign out" width="reading">
    <div class="page-header d-print-none">
        <h1 class="page-title">Sign out</h1>
    </div>
    <div class="alert alert-warning" role="alert" data-testid="signOutNotFinished">
        You are signed out of this site, and this browser will not be signed back in by itself.
        The member system could not be told just now, so your sign-in there lasts until it ends by itself.
        To end it sooner, sign in again later and sign out, or end it from Sign-in and security on another device.
    </div>
    <x-button variant="primary" :href="route('public.home')">Go to the home page</x-button>
</x-layouts.public>
