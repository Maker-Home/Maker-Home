{{--
    The frame of every sign-in page (API-13, SEC-18, D190): a plain server page with no
    script but the pages' one for a passkey, which a page that offers one loads from this server, no style
    attribute and no <style> element, which loads nothing from another host. It shows the
    kit's light theme in the kit's centred card, as the reference frontend shows a page for nobody signed in
    (`docs/reference/architecture.md`); its two stylesheets,
    the kit's and public/assets/signIn.css, are the server's own copies, each address carrying the file's
    modification time so a changed file is fetched again. Its icon, public/assets/icon.svg, is the server's
    copy of the reference frontend's, so a browser asks for no other. The organization's name, from its settings, heads
    the card and ends the title (OPS-9); no page writes it in. Where the organization has a logo, it heads the card
    in the name's place, read from the server's own public address, with the name as its text alternative. Every value is written with {{ }},
    which escapes it. A page gives its title and its content; what went wrong with a form, and a word
    the page it came from left, are shown above the content.
--}}
@php
    $stylesheets = [];
    foreach (['assets/vendor/tabler/tabler.min.css', 'assets/signIn.css'] as $stylesheet) {
        $stylesheets[] = '/'.$stylesheet.'?v='.(int) filemtime(public_path($stylesheet));
    }
    $icon = '/assets/icon.svg?v='.(int) filemtime(public_path('assets/icon.svg'));
@endphp
<!doctype html>
<html lang="en" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>@yield('title'){{ ($organization ?? '') !== '' ? ' · '.$organization : '' }}</title>
    @foreach ($stylesheets as $stylesheet)
        <link rel="stylesheet" href="{{ $stylesheet }}">
    @endforeach
    <link rel="icon" type="image/svg+xml" href="{{ $icon }}">
</head>
<body class="mh-sign-in d-flex flex-column">
<div class="page page-center">
    <div class="container container-tight py-4">
        <header class="text-center mb-4">
            @if (($logo ?? null) !== null)
                <img class="mh-sign-in-logo" src="/api/v1/organization/logos/{{ $logo['id'] }}" alt="{{ $organization ?? '' }}" width="{{ $logo['width'] }}" height="{{ $logo['height'] }}" data-testid="organization-logo">
            @elseif (($organization ?? '') !== '')
                <p class="mh-sign-in-name mb-0" data-testid="organization">{{ $organization }}</p>
            @endif
        </header>
        <main class="card card-md">
            <div class="card-body">
                <h1 class="h2 mb-4">@yield('title')</h1>
                @if (session('status'))
                    <p role="status" data-testid="status">{{ session('status') }}</p>
                @endif
                @if ($errors->any())
                    <div role="alert" data-testid="errors">
                        <ul>
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                        @if (session(\App\Http\Controllers\SignIn\SignInPageController::TOO_SHORT_KEY))
                            <p><a href="/signIn/reset" data-testid="reset-link">Get a link to choose a new password</a></p>
                        @endif
                    </div>
                @endif
                @yield('content')
            </div>
        </main>
    </div>
</div>
</body>
</html>
