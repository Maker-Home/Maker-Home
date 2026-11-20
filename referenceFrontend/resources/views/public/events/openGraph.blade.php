{{--
    An event's Open Graph tags, in the head of its own page (App\Http\Controllers\Public\Events\ShowEvent,
    docs/design.md EVT-42, EVT-38), so a chat place or a social network that shows a link draws the event:
    its title, the type `website` and the page's own address, and, where the event has a picture the
    public may see (App\Support\Events\ShownEventPicture, read as nobody whoever asks), the picture's absolute address, the same that
    the server hands to each place the event is posted. An event answered in its short form has no picture
    and no og:image. $event is readEvent's answer.
--}}
@php
    $openGraphPicture = \App\Support\Events\ShownEventPicture::of($event, false);
@endphp
<meta property="og:title" content="{{ $event->title }}">
<meta property="og:type" content="website">
<meta property="og:url" content="{{ route('events.event', ['eventId' => $event->id]) }}">
@if ($openGraphPicture !== null)
    <meta property="og:image" content="{{ url($openGraphPicture->path) }}">
@endif
