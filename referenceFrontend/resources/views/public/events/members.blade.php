{{--
    An event for members, which the server answered a caller outside its audience in its short form
    (App\Http\Controllers\Public\Events\ShowEvent): its title, when it is and the server's one sentence that
    says who it is for, in the member's layout for a person signed in and in the public layout for a
    visitor. The panel itself is public/events/membersPanel.blade.php. Above it, the refusal the last
    press left ($refusal), where one did: a refusal of an event walk-in code forgets it, and the event is
    then drawn here in its short form. Its head carries the event's Open Graph tags, with no picture
    (public/events/openGraph.blade.php).
--}}
@if ($signedIn)
    <x-layouts.portal :title="$event->title">
        <x-slot:head>@include('public.events.openGraph')</x-slot:head>
        @if (($refusal ?? null) !== null)
            <div class="mb-3" data-testid="eventMembersRefused"><x-refusal :refusal="$refusal" /></div>
        @endif
        @include('public.events.membersPanel')
    </x-layouts.portal>
@else
    <x-layouts.public :title="$event->title" :site-name="$organizationName" :sign-in-return-to="$here">
        <x-slot:head>@include('public.events.openGraph')</x-slot:head>
        @if (($refusal ?? null) !== null)
            <div class="mb-3" data-testid="eventMembersRefused"><x-refusal :refusal="$refusal" /></div>
        @endif
        @include('public.events.membersPanel')
    </x-layouts.public>
@endif
