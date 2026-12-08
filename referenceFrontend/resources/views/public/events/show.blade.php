{{--
    One event's own page (App\Http\Controllers\Public\Events\ShowEvent), a page of its own: in the member's
    layout for a person signed in, and in the public layout for a visitor, under the organization's name,
    with a sign-in that comes back here. The page itself is public/events/panel.blade.php, the same in both.
    Above it, for a person let in with an event walk-in code, one line ($walkInLine): until when they may
    register and pay, or, once registered, that they are on the roster. Its head carries the event's Open
    Graph tags (public/events/openGraph.blade.php). For a person signed in it loads assets/formFits.js,
    which shows the ways to pay of the member's side only while "Another card" is chosen.
--}}
@if ($signedIn)
    <x-layouts.portal :title="$event->title">
        <x-slot:head>@include('public.events.openGraph')</x-slot:head>
        <x-slot:scripts>
            <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        </x-slot:scripts>
        @include('public.events.walkInLine')
        @include('public.events.panel')
    </x-layouts.portal>
@else
    <x-layouts.public :title="$event->title" :site-name="$organizationName" :sign-in-return-to="$here">
        <x-slot:head>@include('public.events.openGraph')</x-slot:head>
        @include('public.events.walkInLine')
        @include('public.events.panel')
    </x-layouts.public>
@endif
