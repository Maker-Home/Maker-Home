{{--
    An event's Open Graph tags, in the head of its own page (App\Http\Controllers\Public\Events\ShowEvent,
    docs/design.md EVT-1, EVT-38), so a chat place or a social network that shows a link draws the event:
    its title, the type `website` and the page's own address, and, for an event open to everyone that has a
    picture, the picture's absolute public address, read as nobody whoever asks, the same that the server
    hands to each place the event is posted (App\Support\Kit\PictureAddress), with its width and height. An
    event answered in its short form has no picture and no og:image. $event is readEvent's answer.
--}}
@use('App\ApiClient\EventAudience')
@use('App\Support\Kit\PictureAddress')
@php
    $openGraphPicture = $event->whoCanCome->audience === EventAudience::Everyone ? $event->picture : null;
    $openGraphAddress = PictureAddress::of($openGraphPicture?->url, true);
@endphp
<meta property="og:title" content="{{ $event->title }}">
<meta property="og:type" content="website">
<meta property="og:url" content="{{ route('events.event', ['eventId' => $event->id]) }}">
@if ($openGraphPicture !== null && $openGraphAddress !== null)
    <meta property="og:image" content="{{ url($openGraphAddress) }}">
    <meta property="og:image:width" content="{{ $openGraphPicture->width }}">
    <meta property="og:image:height" content="{{ $openGraphPicture->height }}">
@endif
