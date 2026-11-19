{{--
    The sign-in form (App\Http\Controllers\SignIn\StartSignIn, SignInWithPassword): with a password
    (<x-sign-in-form>), or with a link sent to the address, and the way to a reset. The address field asks
    for no shape, since on a developer's machine the sample admin signs in with a short name. The password
    field is always drawn empty; after a refusal only the address is put back, with the server's own words
    above the fields, each sentence once: a field's words that repeat the refusal's own are not drawn
    again. A refused request for a link is drawn in the link's region, in the server's words, with its
    address put back there. The link form and the reset page are the link's own pages, reached by their
    paths; the registration panel's "Send me a sign-in link" leads to the link form here (`withLinkTitle`).
--}}
@php
    $linkFieldWords = $linkRefusal === null ? [] : array_values(array_unique(array_filter($linkRefusal->fields, static fn (string $words): bool => $words !== $linkRefusal->message)));
@endphp
<x-layouts.public title="Sign in" width="reading">
    <div class="page-header d-print-none">
        <h1 class="page-title">Sign in</h1>
    </div>
    <div class="row row-cards">
        <div class="col-12 col-md-6">
            <section class="card" aria-labelledby="withPasswordTitle">
                <div class="card-header"><h2 class="card-title" id="withPasswordTitle">With your password</h2></div>
                <div class="card-body">
                    <x-sign-in-form id="signIn" :address="$address" :refusal="$refusal" testid="signInForm" />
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
                    <form method="post" action="/signIn/linkRequest" data-mh-page>
                        @csrf
                        <input type="hidden" name="type" value="signIn">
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
