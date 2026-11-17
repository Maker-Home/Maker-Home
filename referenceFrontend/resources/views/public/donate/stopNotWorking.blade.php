{{--
    The page a donation's stop link leads to when it does not work
    (App\Http\Controllers\Public\Links\ShowStopDonationLinkNotWorking): the API's own words where it gave
    them, and the way to sign in and stop a donation in the Store.
--}}
<x-layouts.public :title="\App\Http\Controllers\Public\Links\ShowStopDonationLinkNotWorking::TITLE" width="reading">
    <x-page-header :title="\App\Http\Controllers\Public\Links\ShowStopDonationLinkNotWorking::TITLE" />
    <x-card title="What you can do" id="stopNotWorkingTitle" testid="stopDonationNotWorking">
        @if ($faults->pageRefusal() !== null)
            <x-refusal :refusal="$faults->pageRefusal()" />
        @endif
        <p>The link may have expired, or the donation may be stopped already. Sign in to see your monthly donations and stop one in the Store.</p>
        <a class="btn btn-primary" href="{{ route('signIn.start', ['returnTo' => '/portal/store']) }}">Sign in</a>
    </x-card>
</x-layouts.public>
