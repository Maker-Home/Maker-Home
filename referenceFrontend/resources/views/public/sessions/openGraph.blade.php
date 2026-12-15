{{--
    A session's Open Graph tags, in the head of its own page (App\Http\Controllers\Public\Sessions\ShowSession,
    docs/design.md EVT-1, EVT-38), so a chat place or a social network that shows a link draws the session:
    its title, the type `website` and the page's own address, and, for a session open to everyone that has a
    picture, the picture's absolute public address, read as nobody whoever asks, the same that the server
    hands to each place the session is posted (App\Support\Kit\PictureUrl), with its width and height. An
    session answered in its short form has no picture and no og:image. $session is readSession's answer.
--}}
@use('App\ApiClient\ProgramAudience')
@use('App\Support\Kit\PictureUrl')
@php
    $openGraphPicture = $session->whoCanCome->audience === ProgramAudience::Everyone ? $session->picture : null;
    $openGraphAddress = PictureUrl::of($openGraphPicture?->url, true);
@endphp
<meta property="og:title" content="{{ $session->title }}">
<meta property="og:type" content="website">
<meta property="og:url" content="{{ route('sessions.show', ['sessionId' => $session->id]) }}">
@if ($openGraphPicture !== null && $openGraphAddress !== null)
    <meta property="og:image" content="{{ url($openGraphAddress) }}">
    <meta property="og:image:width" content="{{ $openGraphPicture->width }}">
    <meta property="og:image:height" content="{{ $openGraphPicture->height }}">
@endif
