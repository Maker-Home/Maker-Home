{{--
    A session for members, which the server answered a caller outside its audience in its short form
    (App\Http\Controllers\Public\Sessions\ShowSession): its title, when it is and the server's one sentence that
    says who it is for, in the member's layout for a person signed in and in the public layout for a
    visitor. The panel itself is public/sessions/membersPanel.blade.php. Above it, the refusal the last
    press left ($refusal), where one did: a refusal of a session walk-in code forgets it, and the session is
    then drawn here in its short form. Its head carries the session's Open Graph tags, with no picture
    (public/sessions/openGraph.blade.php), and for a visitor the page's canonical address and a sentence
    ($canonical, $description, POR-24); a session for members has no Event markup, since it is not open to
    anyone.
--}}
@if ($signedIn)
    <x-layouts.portal :title="$session->title">
        <x-slot:head>@include('public.sessions.openGraph')</x-slot:head>
        @if (($refusal ?? null) !== null)
            <div class="mb-3" data-testid="eventMembersRefused"><x-refusal :refusal="$refusal" /></div>
        @endif
        @include('public.sessions.membersPanel')
    </x-layouts.portal>
@else
    <x-layouts.public :title="$session->title" :site-name="$organizationName" :sign-in-return-to="$here" :canonical="$canonical" :description="$description">
        <x-slot:head>@include('public.sessions.openGraph')</x-slot:head>
        @if (($refusal ?? null) !== null)
            <div class="mb-3" data-testid="eventMembersRefused"><x-refusal :refusal="$refusal" /></div>
        @endif
        @include('public.sessions.membersPanel')
    </x-layouts.public>
@endif
