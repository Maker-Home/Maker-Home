{{--
    One event's own page (App\Http\Controllers\Public\Events\ShowEvent), at the full width: in the
    member's layout for a person signed in, and in the public layout for a visitor, under the
    organization's name, with a sign-in that comes back here. The page itself is the event's panel,
    public/events/panel.blade.php, the same in both. Opened by its address, the calendar is drawn under
    it, as /events draws it ($calendar); fetched for the modal, over the calendar, it is not ($calendar null).
--}}
@if ($signedIn)
    <x-layouts.portal :title="$event->title">
        @include('public.events.panel')
        @if ($calendar !== null)
            <x-calendar :feed="$calendar" title="Coming up" views />
        @endif
    </x-layouts.portal>
@else
    <x-layouts.public :title="$event->title" :site-name="$organizationName" :sign-in-return-to="$here">
        @include('public.events.panel')
        @if ($calendar !== null)
            <x-calendar :feed="$calendar" title="Coming up" views>
                @include('events.membersCard', ['signInHref' => route('signIn.start', ['returnTo' => route('events', [], false)])])
            </x-calendar>
        @endif
    </x-layouts.public>
@endif
