{{--
    An event for members, which the server answered a caller outside its audience in its short form
    (App\Http\Controllers\Public\Events\ShowEvent): its title, when it is and the server's one sentence that
    says who it is for, in the member's layout for a person signed in and in the public layout for a
    visitor. The panel itself is public/events/membersPanel.blade.php.
--}}
@if ($signedIn)
    <x-layouts.portal :title="$event->title">
        @include('public.events.membersPanel')
    </x-layouts.portal>
@else
    <x-layouts.public :title="$event->title" :site-name="$organizationName" :sign-in-return-to="$here">
        @include('public.events.membersPanel')
    </x-layouts.public>
@endif
