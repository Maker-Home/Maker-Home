{{-- The frontend's registered return address, which no browser is sent to (App\Http\Controllers\SignIn\ShowNothingToFinish): nothing to finish, and the way to sign in. --}}
<x-layouts.public title="Sign in" width="reading">
    <x-page-header title="Nothing to finish" />
    <x-alert tone="info" data-testid="nothingToFinish">
        There is no sign-in to finish here. Sign in on this site's own form.
    </x-alert>
    <x-button variant="primary" :href="route('signIn.start', ['returnTo' => route('portal.home', [], false)])">Sign in</x-button>
</x-layouts.public>
