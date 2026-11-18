{{--
    One event's own page (App\Http\Controllers\Public\Events\ShowEvent), at the full width: in the
    member's layout for a person signed in, and in the public layout for a visitor, under the
    organization's name, with a sign-in that comes back here. The page itself is the event's panel,
    public/events/panel.blade.php, the same in both. Opened by its address, the calendar is drawn under
    it, as the home draws it ($calendar); fetched for the modal, over the calendar, it is not ($calendar null).
    Above the panel, for a person let in with an event walk-in code, one line ($walkInLine): until when they
    may register and pay, or, once registered, that they are on the roster.
--}}
@if ($signedIn)
    <x-layouts.portal :title="$event->title">
        @include('public.events.walkInLine')
        @include('public.events.panel')
        @if ($calendar !== null)
            <x-calendar :feed="$calendar" title="Upcoming" views />
        @endif
    </x-layouts.portal>
@else
    <x-layouts.public :title="$event->title" :site-name="$organizationName" :sign-in-return-to="$here">
        @include('public.events.walkInLine')
        @include('public.events.panel')
        @if ($calendar !== null)
            <x-calendar :feed="$calendar" title="Upcoming" views>
                @include('events.membersCard', ['signInHref' => route('signIn.start')])
            </x-calendar>
        @endif
    </x-layouts.public>
@endif
