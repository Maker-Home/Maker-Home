{{--
    One session's own page (App\Http\Controllers\Public\Sessions\ShowSession), a page of its own: in the member's
    layout for a person signed in, and in the public layout for a visitor, under the organization's name,
    with a sign-in that comes back here. The page itself is public/sessions/panel.blade.php, the same in both.
    Above it, for a person let in with a session walk-in code, one line ($walkInLine): until when they may
    register and pay, or, once registered, that they are on the roster. Its head carries the session's Open
    Graph tags (public/sessions/openGraph.blade.php). For a person signed in it loads assets/formFits.js,
    which shows the ways to pay of the member's side only while "Another card" is chosen.
--}}
@if ($signedIn)
    <x-layouts.portal :title="$session->title">
        <x-slot:head>@include('public.sessions.openGraph')</x-slot:head>
        <x-slot:scripts>
            <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        </x-slot:scripts>
        @include('public.sessions.walkInLine')
        @include('public.sessions.panel')
    </x-layouts.portal>
@else
    <x-layouts.public :title="$session->title" :site-name="$organizationName" :sign-in-return-to="$here">
        <x-slot:head>@include('public.sessions.openGraph')</x-slot:head>
        @include('public.sessions.walkInLine')
        @include('public.sessions.panel')
    </x-layouts.public>
@endif
