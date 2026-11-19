{{--
    How the person signs in (App\Http\Controllers\Portal\SignInSecurity\ShowSignInSecurity), the first tab
    of the strip the sign-in and security pages share: three rows, the sign-in email, the password and the
    second factors, each with what `readSignInSecurity` answers of it and its own button to the page that
    changes it. Those pages hold sign-in secrets, so each is a page of its own and never a modal. A change
    made on one of them comes back here with the sentence that says so. The card is a part
    (ShowSignInSecurity::SIGN_IN), which the page's own tab redraws in place.
--}}
<x-layouts.portal :title="\App\Http\Controllers\Portal\SignInSecurity\ShowSignInSecurity::TITLE">
    <x-page-header :title="\App\Http\Controllers\Portal\SignInSecurity\ShowSignInSecurity::TITLE" />
    @include('portal.security.tabs')
    @include('admin.shared.done')
    <section id="{{ \App\Http\Controllers\Portal\SignInSecurity\ShowSignInSecurity::SIGN_IN }}" data-mh-part class="card" aria-labelledby="signInSecurityTitle" data-testid="signInSecurity">
        <div class="card-header"><h2 class="card-title" id="signInSecurityTitle">Your sign-in</h2></div>
        <div class="list-group list-group-flush">
            <div class="list-group-item">
                <div class="row align-items-center g-2">
                    <div class="col-12 col-sm">
                        <div class="fw-bold">Sign-in email</div>
                        <div class="text-secondary text-break" data-testid="signInAddress">{{ $security->signInAddress ?? 'None' }}</div>
                    </div>
                    <div class="col-12 col-sm-auto">
                        <a class="btn btn-outline-primary btn-sm" href="{{ route('portal.security.signInAddress') }}">Change your sign-in email</a>
                    </div>
                </div>
            </div>
            <div class="list-group-item">
                <div class="row align-items-center g-2">
                    <div class="col-12 col-sm">
                        <div class="fw-bold">Password</div>
                        <div class="text-secondary" data-testid="passwordState">{{ $security->hasPassword ? 'You have a password.' : 'You have no password. You can set one.' }}</div>
                    </div>
                    <div class="col-12 col-sm-auto">
                        <a class="btn btn-outline-primary btn-sm" href="{{ route('portal.security.password') }}">{{ $security->hasPassword ? 'Change your password' : 'Set a password' }}</a>
                    </div>
                </div>
            </div>
            <div class="list-group-item">
                <div class="row align-items-center g-2">
                    <div class="col-12 col-sm">
                        <div class="fw-bold">Second factors</div>
                        <div class="text-secondary">Authenticator apps, passkeys and security keys, and recovery codes.</div>
                    </div>
                    <div class="col-12 col-sm-auto">
                        <a class="btn btn-outline-primary btn-sm" href="{{ route('portal.secondFactors') }}">Your second factors</a>
                    </div>
                </div>
            </div>
        </div>
    </section>
</x-layouts.portal>
