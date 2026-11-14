{{--
    The person's sign-in security (App\Http\Controllers\Portal\Security\ShowSecurity): where they are signed
    in, ending one session or all of them, their personal tokens, making one and revoking one, and the way
    to the server's own security page. A form that signs this browser out is marked for the portal's
    script, which forgets what it kept on the phone as the form is sent.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    $sessionsForm = \App\Http\Controllers\Portal\Security\EndSignInSession::FORM;
    $tokensForm = \App\Http\Controllers\Portal\Security\RevokePersonalToken::FORM;
    $makeForm = \App\Http\Controllers\Portal\Security\MakePersonalToken::FORM;
    $nameFault = $faults->fieldFor($makeForm, 'name');
@endphp
<x-layouts.portal title="Security">
    <div class="page-header d-print-none">
        <h1 class="page-title">Security</h1>
    </div>
    @if ($faults->done !== null)
        <div class="alert alert-success" role="status" data-testid="done">{{ $faults->done }}</div>
    @endif
    <div class="row row-cards">
        <div class="col-12">
            <section class="card" aria-labelledby="signInTitle" data-testid="serverSecurity">
                <div class="card-header"><h2 class="card-title" id="signInTitle">How you sign in</h2></div>
                <div class="card-body">
                    <p>Your password, the address you sign in with and your second factor are changed on the member system's own sign-in pages.</p>
                    <a class="btn btn-outline-primary" href="{{ $serverSecurity }}">Change how you sign in</a>
                </div>
            </section>
        </div>
        <div class="col-12">
            <section class="card" aria-labelledby="sessionsTitle" data-testid="signInSessions">
                <div class="card-header"><h2 class="card-title" id="sessionsTitle">Where you are signed in</h2></div>
                @if ($faults->refusalFor($sessionsForm) !== null)
                    <div class="card-body pb-0"><x-refusal :refusal="$faults->refusalFor($sessionsForm)" /></div>
                @endif
                <div class="list-group list-group-flush">
                    @foreach ($sessions->items as $signInSession)
                        <div class="list-group-item">
                            <div class="row align-items-center g-2">
                                <div class="col-12 col-sm">
                                    <div class="fw-bold">{{ $signInSession->device }} @if ($signInSession->current)<span class="badge bg-info-lt">This browser</span>@endif</div>
                                    <div class="text-secondary">First seen {{ $moments->show($signInSession->firstSeenAt) }}; last used {{ $moments->show($signInSession->lastUsedAt) }}</div>
                                </div>
                                <div class="col-12 col-sm-auto">
                                    <form method="post" action="{{ route('portal.security.end', ['signInSessionId' => $signInSession->id]) }}" @if ($signInSession->current) data-mh-sign-out @endif>
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-outline-danger btn-sm">{{ $signInSession->current ? 'Sign out here' : 'End it' }}<span class="visually-hidden"> on {{ $signInSession->device }}</span></button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
                <x-admin.pager :cursor="$sessions->nextCursor" label="Pages of the sessions" footer />
                <div class="card-footer">
                    <button type="button" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#endAll">Sign out everywhere</button>
                </div>
            </section>
        </div>
        <div class="col-12 col-lg-7">
            <section class="card" aria-labelledby="tokensTitle" data-testid="personalTokens">
                <div class="card-header"><h2 class="card-title" id="tokensTitle">Personal tokens</h2></div>
                @if ($faults->refusalFor($tokensForm) !== null)
                    <div class="card-body pb-0"><x-refusal :refusal="$faults->refusalFor($tokensForm)" /></div>
                @endif
                <div class="list-group list-group-flush">
                    @forelse ($tokens->items as $personalToken)
                        <div class="list-group-item">
                            <div class="row align-items-center g-2">
                                <div class="col-12 col-sm">
                                    <div class="fw-bold">{{ $personalToken->name }}</div>
                                    <div class="text-secondary">Made {{ $moments->show($personalToken->createdAt) }}; last used {{ $moments->show($personalToken->lastUsedAt) }}; ends {{ $moments->show($personalToken->expiresAt) }}</div>
                                </div>
                                <div class="col-12 col-sm-auto">
                                    <form method="post" action="{{ route('portal.security.revokeToken', ['personalTokenId' => $personalToken->id]) }}">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-outline-danger btn-sm">Revoke<span class="visually-hidden"> {{ $personalToken->name }}</span></button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    @empty
                        <div class="list-group-item">You have made no personal tokens.</div>
                    @endforelse
                </div>
                <x-admin.pager :cursor="$tokens->nextCursor" name="tokensCursor" label="Pages of the personal tokens" footer />
            </section>
        </div>
        <div class="col-12 col-lg-5">
            <section class="card" aria-labelledby="makeTokenTitle">
                <div class="card-header"><h2 class="card-title" id="makeTokenTitle">Make a personal token</h2></div>
                <div class="card-body">
                    @if ($faults->refusalFor($makeForm) !== null)
                        <x-refusal :refusal="$faults->refusalFor($makeForm)" />
                    @endif
                    <form method="post" action="{{ route('portal.security.makeToken') }}" novalidate data-testid="makeTokenForm">
                        @csrf
                        <div class="mb-3">
                            <label class="form-label" for="tokenName">What it is for</label>
                            <input type="text" @class(['form-control', 'is-invalid' => $nameFault !== null]) id="tokenName" name="name"
                                   value="{{ $faults->form === $makeForm ? old('name', '') : '' }}" maxlength="80" autocomplete="off"
                                   @if ($nameFault !== null) aria-invalid="true" @endif
                                   aria-describedby="tokenNameHint{{ $nameFault !== null ? ' tokenNameError' : '' }}">
                            <div class="form-hint" id="tokenNameHint">A token reads your own records and acts for you in your own scripts. It carries none of your roles and cannot pay for anything.</div>
                            @if ($nameFault !== null)
                                <div class="invalid-feedback" id="tokenNameError">{{ $nameFault }}</div>
                            @endif
                        </div>
                        <p class="form-hint">Making a token asks you to prove it is you again. It is shown once, on the next page.</p>
                        <button type="submit" class="btn btn-primary">Make the token</button>
                    </form>
                </div>
            </section>
        </div>
    </div>
    <div class="modal modal-blur fade" id="endAll" tabindex="-1" aria-labelledby="endAllTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <form method="post" action="{{ route('portal.security.endAll') }}" data-mh-sign-out>
                    @csrf
                    @method('DELETE')
                    <div class="modal-header">
                        <h2 class="modal-title h3" id="endAllTitle">Sign out everywhere?</h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">Every session ends, this browser's included. Your personal tokens go on working: revoke each by itself.</div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Stay signed in</button>
                        <button type="submit" class="btn btn-danger">Sign out everywhere</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-layouts.portal>
