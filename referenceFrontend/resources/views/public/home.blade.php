{{--
    The visitor's home (App\Http\Controllers\Public\ShowHome), as the first approved sketch has it: the
    headline block in the organization's own words (<x-hero>, App\Support\Calendar\CalendarHeadline), then
    the Announcements card ($announcements, announcements.card), not drawn where there is none, then
    the calendar at the page's centre as the server lists it for a visitor (<x-calendar>), with its three
    views and, under its list, the line that gives the public calendar feed, and beside it the card that
    leads members in, which stands under the month on a wide screen and under the calendar on a phone, and under it the card a visitor joins a mailing list from
    (public/lists/joinCard), where a list is open to the public. No sentence about the organization is written here.
--}}
<x-layouts.public title="Home" :site-name="$organizationName" :canonical="route('public.home')" :description="'The calendar of classes and events at '.$organizationName.'.'">
    <x-slot:lead>
        <x-hero :eyebrow="\App\Support\Calendar\CalendarHeadline::EYEBROW" :title="$headline->headline" testid="welcome">{{ $headline->line }}</x-hero>
    </x-slot:lead>
    @include('announcements.card', ['announcements' => $announcements])
    <x-calendar :feed="$calendar" title="Upcoming" views feed-line>
        @include('sessions.membersCard', ['signInHref' => route('signIn.start')])
        @if ($joinCard !== null)
            @include('public.lists.joinCard', ['card' => $joinCard, 'plain' => true])
        @endif
    </x-calendar>
</x-layouts.public>
