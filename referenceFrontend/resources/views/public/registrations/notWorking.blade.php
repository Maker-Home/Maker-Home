{{--
    The page a registration's link leads to when it does not work
    (App\Http\Controllers\Public\Registrations\ShowRegistrationLinkNotWorking): the API's own words where
    it gave them, and the way to sign in and see one's registrations.
--}}
@use('App\Http\Controllers\Public\Registrations\ShowRegistrationLinkNotWorking')
<x-layouts.public :title="ShowRegistrationLinkNotWorking::TITLE" width="reading">
    <x-page-header :title="ShowRegistrationLinkNotWorking::TITLE" />
    <x-card title="What you can do" id="registrationNotWorkingTitle" testid="registrationLinkNotWorking">
        @if ($faults->pageRefusal() !== null)
            <x-refusal :refusal="$faults->pageRefusal()" />
        @endif
        <p>The link may have expired, since the session has ended, or it may have been used already. Sign in to see your registrations.</p>
        <x-button variant="primary" :href="route('signIn.start', ['returnTo' => '/portal/registrations'])">Sign in</x-button>
    </x-card>
</x-layouts.public>
