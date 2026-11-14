{{--
    How the person signs in (App\Http\Controllers\Portal\SignInSecurity\ShowSignInSecurity): the address
    and whether they have a password, as `readSignInSecurity` answers them, each with the way to the page
    that changes it, and the way to their second factors (/portal/security/secondFactors). A change made on
    one of those pages comes back here with the sentence that says so.
--}}
<x-layouts.portal title="How you sign in">
    <div class="page-header d-print-none">
        <h1 class="page-title">How you sign in</h1>
    </div>
    @if ($faults->done !== null)
        <div class="alert alert-success" role="status" data-testid="done">{{ $faults->done }}</div>
    @endif
    <div class="row row-cards">
        <div class="col-12 col-lg-8">
            <section class="card" aria-labelledby="signInSecurityTitle" data-testid="signInSecurity">
                <div class="card-header"><h2 class="card-title" id="signInSecurityTitle">Your sign-in</h2></div>
                <div class="list-group list-group-flush">
                    <div class="list-group-item">
                        <div class="row align-items-center g-2">
                            <div class="col-12 col-sm">
                                <div class="fw-bold">Sign-in address</div>
                                <div class="text-secondary" data-testid="signInAddress">{{ $security->signInAddress ?? 'None' }}</div>
                            </div>
                            <div class="col-12 col-sm-auto">
                                <a class="btn btn-outline-primary btn-sm" href="{{ route('portal.security.signInAddress') }}">Change your sign-in address</a>
                            </div>
                        </div>
                    </div>
                    <div class="list-group-item">
                        <div class="row align-items-center g-2">
                            <div class="col-12 col-sm">
                                <div class="fw-bold">Password</div>
                                <div class="text-secondary" data-testid="passwordState">{{ $security->hasPassword ? 'You have a password.' : 'You have no password that signs you in. You can set one.' }}</div>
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
                                <a class="btn btn-outline-primary btn-sm" href="/portal/security/secondFactors">Your second factors</a>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="card-footer">
                    <a href="{{ route('portal.security') }}">Back to security</a>
                </div>
            </section>
        </div>
    </div>
</x-layouts.portal>
