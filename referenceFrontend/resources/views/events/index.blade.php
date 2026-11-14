{{--
    The calendar of classes and events (App\Http\Controllers\Events\ShowCalendar), at the full width: in
    the member's layout for a person signed in, with the chips only a member has, and in the public layout
    for a visitor, under the organization's name, with a sign-in that comes back here. The page itself is
    events/calendar.blade.php, the same in both.
--}}
@if ($signedIn)
    <x-layouts.portal title="Classes and events">
        @include('events.calendar', ['member' => true])
    </x-layouts.portal>
@else
    <x-layouts.public title="Classes and events" :site-name="$organizationName" :sign-in-return-to="route('events', [], false)">
        @include('events.calendar', ['member' => false])
    </x-layouts.public>
@endif
