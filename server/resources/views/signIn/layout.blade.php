{{--
    The frame of every sign-in page (docs/design.md API-13, SEC-18): a plain server page with no script
    and no style of its own, which loads nothing from another host. Every value is written with {{ }},
    which escapes it. A page gives its title and its content; what went wrong with a form, and a word
    the page it came from left, are shown above the content.
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>@yield('title')</title>
</head>
<body>
<main>
    <h1>@yield('title')</h1>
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
        </div>
    @endif
    @yield('content')
</main>
</body>
</html>
