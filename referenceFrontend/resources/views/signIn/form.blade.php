{{--
    The sign-in form (App\Http\Controllers\SignIn\StartSignIn, SignInWithPassword): with a password, or
    with a link sent to the address, and the way to a reset. The address field asks for no shape, since on
    a developer's machine the sample admin signs in with a short name. The password field is always drawn
    empty; after a refusal only the address is put back, with the server's own words above the form, each
    sentence once: a field's words that repeat the refusal's own are not drawn again. A refused request
    for a link is drawn in the link's region, in the server's words, with its address put back there. The
    link form and the reset page are the link's own pages, reached by their paths.
--}}
@php
    $fieldWords = $refusal === null ? [] : array_values(array_unique(array_filter($refusal->fields, static fn (string $words): bool => $words !== $refusal->message)));
    $linkFieldWords = $linkRefusal === null ? [] : array_values(array_unique(array_filter($linkRefusal->fields, static fn (string $words): bool => $words !== $linkRefusal->message)));
@endphp
<x-layouts.public title="Sign in" width="reading">
    <div class="page-header d-print-none">
        <h1 class="page-title">Sign in</h1>
    </div>
    @if ($refusal !== null)
        <div class="alert alert-danger" role="alert" data-testid="signInError" data-code="{{ $refusal->code }}">
            <h2 class="alert-title h4">{{ $refusal->message }}</h2>
            @if ($fieldWords !== [])
                <ul class="mb-0">
                    @foreach ($fieldWords as $fieldMessage)
                        <li>{{ $fieldMessage }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif
    <div class="row row-cards">
        <div class="col-12 col-md-6">
            <section class="card" aria-labelledby="withPasswordTitle">
                <div class="card-header"><h2 class="card-title" id="withPasswordTitle">With your password</h2></div>
                <div class="card-body">
                    <form method="post" action="{{ route('signIn.password') }}" data-testid="signInForm">
                        @csrf
                        <div class="mb-3">
                            <label class="form-label" for="signInAddress">Email address</label>
                            <input type="text" class="form-control" id="signInAddress" name="address" value="{{ $address }}" required autocomplete="username" autocapitalize="none" spellcheck="false">
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="signInPassword">Password</label>
                            <input type="password" class="form-control" id="signInPassword" name="password" value="" required autocomplete="current-password">
                        </div>
                        <button type="submit" class="btn btn-primary w-100">Sign in</button>
                    </form>
                    <p class="mt-3 mb-0"><a href="/signIn/reset">Forgot your password?</a></p>
                </div>
            </section>
        </div>
        <div class="col-12 col-md-6">
            <section class="card" aria-labelledby="withLinkTitle">
                <div class="card-header"><h2 class="card-title" id="withLinkTitle">With a link sent to your email</h2></div>
                <div class="card-body">
                    @if ($linkRefusal !== null)
                        <div class="alert alert-danger" role="alert" data-testid="signInLinkError" data-code="{{ $linkRefusal->code }}">
                            <h3 class="alert-title h4">{{ $linkRefusal->message }}</h3>
                            @if ($linkFieldWords !== [])
                                <ul class="mb-0">
                                    @foreach ($linkFieldWords as $fieldMessage)
                                        <li>{{ $fieldMessage }}</li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    @endif
                    <form method="post" action="/signIn/linkRequest">
                        @csrf
                        <input type="hidden" name="kind" value="signIn">
                        <div class="mb-3">
                            <label class="form-label" for="linkAddress">Email address</label>
                            <input type="text" class="form-control" id="linkAddress" name="address" value="{{ $linkAddress }}" required autocomplete="username" autocapitalize="none" spellcheck="false">
                        </div>
                        <button type="submit" class="btn btn-secondary w-100">Send me a sign-in link</button>
                    </form>
                </div>
            </section>
        </div>
    </div>
</x-layouts.public>
