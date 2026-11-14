{{--
    The calendar page's own content, in whichever layout events/index.blade.php chose: its head, and the
    calendar with its three views (list, month, week) and its chips. `member` adds the chips only a
    signed-in member has.
--}}
<x-page-header title="Classes and events">
    What is coming up. Each line leads to its class or event.
</x-page-header>
<x-calendar title="Coming up" views :member="$member" />
