{{--
    The calendar of classes and events (App\Http\Controllers\Events\ShowCalendar), at the full width, under
    the headline block in the organization's own words (<x-hero>): in the member's layout for a person
    signed in, and in the public layout for a visitor, under the organization's name, with a sign-in that
    comes back here and the card that leads members in. The calendar is the same in both, with its three
    views, as the server lists it for the caller.
--}}
@if ($signedIn)
    <x-layouts.portal title="Classes and events">
        <x-slot:lead>
            <x-hero :eyebrow="\App\Support\Calendar\CalendarHeadline::EYEBROW" :title="$headline->headline" testid="welcome">{{ $headline->line }}</x-hero>
        </x-slot:lead>
        <x-calendar :feed="$calendar" title="Coming up" views />
    </x-layouts.portal>
@else
    <x-layouts.public title="Classes and events" :site-name="$organizationName" :sign-in-return-to="route('events', [], false)">
        <x-slot:lead>
            <x-hero :eyebrow="\App\Support\Calendar\CalendarHeadline::EYEBROW" :title="$headline->headline" testid="welcome">{{ $headline->line }}</x-hero>
        </x-slot:lead>
        <x-calendar :feed="$calendar" title="Coming up" views>
            @include('events.membersCard', ['signInHref' => route('signIn.start', ['returnTo' => route('events', [], false)])])
        </x-calendar>
    </x-layouts.public>
@endif
