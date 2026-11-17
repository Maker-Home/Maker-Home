{{--
    The published specification, for a person to read (docs/design.md API-9). Every value is written
    with {{ }}, which escapes it. The page has no script and no style of its own, and loads nothing
    from another host; its policy allows none.
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $outline['title'] }} {{ $outline['version'] }}</title>
</head>
<body>
<header>
    <h1>{{ $outline['title'] }}</h1>
    <p>Version {{ $outline['version'] }}. The contract itself, as JSON: <a href="/api/v1/specification">/api/v1/specification</a>.</p>
</header>
<main>
    <section aria-labelledby="about">
        <h2 id="about">About this API</h2>
        @foreach (preg_split('/\n\s*\n/', $outline['description']) ?: [] as $paragraph)
            <p>{{ $paragraph }}</p>
        @endforeach
    </section>
    <nav aria-labelledby="contents">
        <h2 id="contents">Contents</h2>
        <ul>
            @foreach ($outline['tags'] as $tag)
                <li><a href="#tag-{{ $tag['name'] }}">{{ $tag['name'] }}</a></li>
            @endforeach
            <li><a href="#catalogues">Catalogues</a></li>
        </ul>
    </nav>
    @if ($outline['signInPages'] !== [])
        <section aria-labelledby="sign-in">
            <h2 id="sign-in">Signing in</h2>
            <dl>
                @foreach ($outline['signInPages'] as $signInPage)
                    <dt>{{ $signInPage['name'] }}: <code>{{ $signInPage['address'] }}</code></dt>
                    <dd>{{ $signInPage['purpose'] }}</dd>
                @endforeach
            </dl>
        </section>
    @endif
    @foreach ($outline['tags'] as $tag)
        <section id="tag-{{ $tag['name'] }}" aria-labelledby="heading-{{ $tag['name'] }}">
            <h2 id="heading-{{ $tag['name'] }}">{{ $tag['name'] }}</h2>
            @if ($tag['description'] !== '')
                <p>{{ $tag['description'] }}</p>
            @endif
            @foreach ($tag['operations'] as $operation)
                <article id="operation-{{ $operation['operationId'] }}" aria-labelledby="title-{{ $operation['operationId'] }}">
                    <h3 id="title-{{ $operation['operationId'] }}">{{ $operation['operationId'] }}: {{ $operation['summary'] }}</h3>
                    <p><code>{{ $operation['method'] }} {{ $operation['path'] }}</code></p>
                    @if ($operation['description'] !== '')
                        <p>{{ $operation['description'] }}</p>
                    @endif
                    <dl>
                        <dt>Permission</dt>
                        <dd>{{ $operation['permission'] }}</dd>
                        <dt>Rate limit class</dt>
                        <dd>{{ $operation['rateLimitClass'] }}</dd>
                        <dt>Reauthentication</dt>
                        <dd>{{ $operation['reauthentication'] }}</dd>
                        <dt>Scopes</dt>
                        <dd>{{ $operation['scopes'] }}</dd>
                    </dl>
                    @foreach (['parameters' => 'Parameters', 'requestFields' => 'Request fields', 'answerFields' => 'Response fields'] as $part => $heading)
                        @if ($operation[$part] !== [])
                            <h4>{{ $heading }}</h4>
                            <table>
                                <thead><tr><th>Name</th><th>Type</th><th>Required</th><th>Meaning</th></tr></thead>
                                <tbody>
                                @foreach ($operation[$part] as $field)
                                    <tr><td><code>{{ $field['name'] }}</code></td><td>{{ $field['type'] }}</td><td>{{ $field['required'] ? 'yes' : 'no' }}</td><td>{{ $field['description'] }}</td></tr>
                                @endforeach
                                </tbody>
                            </table>
                        @endif
                    @endforeach
                    <h4>Responses</h4>
                    <table>
                        <thead><tr><th>Status</th><th>Meaning</th><th>Refusal codes</th></tr></thead>
                        <tbody>
                        @foreach ($operation['statuses'] as $status)
                            <tr><td>{{ $status['status'] }}</td><td>{{ $status['description'] }}</td><td>{{ $status['refusals'] }}</td></tr>
                        @endforeach
                        </tbody>
                    </table>
                </article>
            @endforeach
        </section>
    @endforeach
    <section aria-labelledby="catalogues">
        <h2 id="catalogues">Catalogues</h2>
        @foreach ($outline['catalogues'] as $catalogue)
            <section id="catalogue-{{ $catalogue['name'] }}" aria-labelledby="catalogue-heading-{{ $catalogue['name'] }}">
                <h3 id="catalogue-heading-{{ $catalogue['name'] }}">{{ $catalogue['name'] }}</h3>
                <dl>
                    @foreach ($catalogue['entries'] as $entry)
                        <dt><code>{{ $entry['name'] }}</code></dt>
                        <dd>{{ $entry['meaning'] }}</dd>
                    @endforeach
                </dl>
            </section>
        @endforeach
    </section>
</main>
</body>
</html>
