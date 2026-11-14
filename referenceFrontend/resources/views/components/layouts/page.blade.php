{{--
    The page shell every face shares: the kit's stylesheet and script, the frontend's own stylesheet,
    a skip link, the face's navigation, the page, and the footer with the link to the source (POR-17).
    Every page shows the kit's dark theme (D190), chosen here on the root element; there is no switcher,
    and no choice is kept in the browser.
    Every page loads the two scripts every form shares: every POST form is sent once (assets/sendOnce.js),
    and a form marked data-mh-sign-out forgets what the portal keeps on the device (assets/signOut.js).
    Each file's address carries its modification time, so a changed file is fetched again. No inline
    script and no style attribute (SEC-18). A face adds to the head with the `head` slot (a manifest
    link) and its own script files with the `scripts` slot, each a file of the frontend's own origin.
    The title ends with `siteName`: the organization's name, which a signed-in face reads from the API
    and passes (OPS-9), or the system's own on a page that reads nothing from the API.

    Where an action or the page itself asked the person to confirm it is them, the dialog is drawn open
    at the top of the page (docs/design.md SEC-59, App\Services\Admin\FreshProofs::dialogFor()), with
    the dialog's script and, where a passkey is a way, the passkey's script. The page under it is drawn
    as it always is, so with script off the dialog is a box above it.
--}}
@props(['title', 'navigation' => null, 'bodyClass' => '', 'head' => null, 'scripts' => null, 'siteName' => 'MakerHome'])
@php
    $assets = ['assets/vendor/tabler/tabler.min.css', 'assets/app.css', 'assets/vendor/tabler/tabler.min.js', 'assets/sendOnce.js', 'assets/signOut.js'];
    $versioned = [];
    foreach ($assets as $asset) {
        $versioned[$asset] = '/'.$asset.'?v='.(int) filemtime(public_path($asset));
    }
    $confirmDialog = request()->hasSession() ? app(\App\Services\Admin\FreshProofs::class)->dialogFor(request()->getPathInfo()) : null;
    $dialogScripts = [];
    if ($confirmDialog !== null) {
        $dialogScripts[] = 'assets/confirm.js';
        if ($confirmDialog->passkeyOptions !== null) {
            $dialogScripts[] = 'assets/passkey.js';
        }
    }
@endphp
<!doctype html>
<html lang="en" data-bs-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} · {{ $siteName }}</title>
    <link rel="stylesheet" href="{{ $versioned['assets/vendor/tabler/tabler.min.css'] }}">
    <link rel="stylesheet" href="{{ $versioned['assets/app.css'] }}">
    <script src="{{ $versioned['assets/vendor/tabler/tabler.min.js'] }}" defer></script>
    <script src="{{ $versioned['assets/sendOnce.js'] }}" defer></script>
    <script src="{{ $versioned['assets/signOut.js'] }}" defer></script>
    {{ $head }}
    {{ $scripts }}
    @foreach ($dialogScripts as $script)
        <script src="/{{ $script }}?v={{ (int) filemtime(public_path($script)) }}" defer></script>
    @endforeach
</head>
<body class="{{ $bodyClass }}">
    <a class="visually-hidden-focusable mh-skip-link" href="#main">Skip to the page</a>
    <div class="page">
        {{ $navigation }}
        <div class="page-wrapper">
            <main id="main" class="page-body" tabindex="-1">
                @if ($confirmDialog !== null)
                    <x-confirm-dialog :dialog="$confirmDialog" />
                @endif
                <div class="container-xl">
                    {{ $slot }}
                </div>
            </main>
            <x-source-footer />
        </div>
    </div>
</body>
</html>
