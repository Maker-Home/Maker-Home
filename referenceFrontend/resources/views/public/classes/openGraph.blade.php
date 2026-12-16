{{--
    A program's Open Graph tags, in the head of its page for a visitor (App\Http\Controllers\Public\Classes\ShowProgram,
    docs/design.md POR-24), so a chat place or a social network that shows a link draws the program: its name,
    the type `website` and the page's canonical address ($canonical), and, for a program open to everyone
    that has a picture, the picture's absolute public address (App\Support\Kit\PictureUrl), with its width and
    height. $program is readProgram's answer.
--}}
@use('App\ApiClient\ProgramAudience')
@use('App\Support\Kit\PictureUrl')
@php
    $openGraphPicture = $program->whoCanCome->audience === ProgramAudience::Everyone ? $program->picture : null;
    $openGraphAddress = PictureUrl::of($openGraphPicture?->url, true);
@endphp
<meta property="og:title" content="{{ $program->name }}">
<meta property="og:type" content="website">
<meta property="og:url" content="{{ $canonical }}">
@if ($openGraphPicture !== null && $openGraphAddress !== null)
    <meta property="og:image" content="{{ url($openGraphAddress) }}">
    <meta property="og:image:width" content="{{ $openGraphPicture->width }}">
    <meta property="og:image:height" content="{{ $openGraphPicture->height }}">
@endif
