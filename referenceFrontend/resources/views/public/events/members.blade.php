{{--
    An event for members, asked for by a caller outside its audience (App\Http\Controllers\Public\Events\ShowEvent):
    the server's own sentence and nothing of the event, in the member's layout for a person signed in and
    in the public layout for a visitor. The panel itself is public/events/membersPanel.blade.php.
--}}
@if ($signedIn)
    <x-layouts.portal :title="$refusal->message">
        @include('public.events.membersPanel')
    </x-layouts.portal>
@else
    <x-layouts.public :title="$refusal->message" :site-name="$organizationName" :sign-in-return-to="$here">
        @include('public.events.membersPanel')
    </x-layouts.public>
@endif
