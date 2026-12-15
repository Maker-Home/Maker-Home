{{--
    The page a waiting list's link leads to when it does not work
    (App\Http\Controllers\Public\Waitlist\ShowWaitlistLinkNotWorking): that it no longer works, the API's
    own words where it gave them, and the way to the sessions.
--}}
@use('App\Http\Controllers\Public\Waitlist\ShowWaitlistLinkNotWorking')
<x-layouts.public :title="ShowWaitlistLinkNotWorking::TITLE" width="reading">
    <x-page-header :title="ShowWaitlistLinkNotWorking::TITLE" />
    <x-card title="What you can do" id="waitlistNotWorkingTitle" testid="waitlistLinkNotWorking">
        @if ($faults->pageRefusal() !== null)
            <x-refusal :refusal="$faults->pageRefusal()" />
        @endif
        <p>{{ ShowWaitlistLinkNotWorking::WORDS }}</p>
        <x-button variant="primary" :href="route('events')">See upcoming sessions</x-button>
    </x-card>
</x-layouts.public>
