{{--
    The signed-in person's sign-in sessions and personal tokens (App\Http\Controllers\Admin\Sessions\ShowSessions),
    each list a page at a time: ending one session or all of them, making a token and revoking one.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $refused = $refused instanceof \App\Support\Api\ShownRefusal ? $refused : null;
@endphp
<x-layouts.admin title="Sign-in sessions">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col"><h1 class="page-title">Sign-in sessions</h1></div>
            <div class="col-auto">
                <button type="button" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#endAll">Sign out everywhere</button>
            </div>
        </div>
    </div>
    <x-admin.flash />
    <div class="row row-cards">
        <div class="col-12">
            <section class="card" aria-labelledby="sessionsTitle" data-testid="signInSessions">
                <div class="card-header"><h2 class="card-title" id="sessionsTitle">Where you are signed in</h2></div>
                <div class="table-responsive" tabindex="0" role="region" aria-label="The sessions, which scroll sideways on a narrow screen">
                    <table class="table card-table table-vcenter">
                        <thead>
                            <tr><th scope="col">Device</th><th scope="col">First seen</th><th scope="col">Last used</th><th scope="col"><span class="visually-hidden">End</span></th></tr>
                        </thead>
                        <tbody>
                            @foreach ($sessions->items as $signInSession)
                                <tr>
                                    <td>{{ $signInSession->device }} @if ($signInSession->current)<span class="badge bg-info-lt">This browser</span>@endif</td>
                                    <td>{{ $moments->show($signInSession->firstSeenAt) }}</td>
                                    <td>{{ $moments->show($signInSession->lastUsedAt) }}</td>
                                    <td>
                                        <form method="post" action="{{ route('admin.sessions.end', ['signInSessionId' => $signInSession->id]) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-outline-danger btn-sm">{{ $signInSession->current ? 'Sign out here' : 'End it' }}<span class="visually-hidden"> on {{ $signInSession->device }}</span></button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="card-footer"><x-admin.pager :cursor="$sessions->nextCursor" label="Pages of the sessions" /></div>
            </section>
        </div>
        <div class="col-12 col-lg-7">
            <section class="card" aria-labelledby="tokensTitle" data-testid="personalTokens">
                <div class="card-header"><h2 class="card-title" id="tokensTitle">Personal tokens</h2></div>
                <div class="list-group list-group-flush">
                    @forelse ($tokens->items as $personalToken)
                        <div class="list-group-item">
                            <div class="row align-items-center g-2">
                                <div class="col">
                                    {{ $personalToken->name }}
                                    <div class="text-secondary">Made {{ $moments->show($personalToken->createdAt) }}; last used {{ $moments->show($personalToken->lastUsedAt) }}; ends {{ $moments->show($personalToken->expiresAt) }}</div>
                                </div>
                                <div class="col-auto">
                                    <form method="post" action="{{ route('admin.sessions.revokeToken', ['personalTokenId' => $personalToken->id]) }}">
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
                <div class="card-footer"><x-admin.pager :cursor="$tokens->nextCursor" name="tokensCursor" label="Pages of the personal tokens" /></div>
            </section>
        </div>
        <div class="col-12 col-lg-5">
            <section class="card" aria-labelledby="makeTokenTitle">
                <div class="card-header"><h2 class="card-title" id="makeTokenTitle">Make a personal token</h2></div>
                <div class="card-body">
                    <form method="post" action="{{ route('admin.sessions.makeToken') }}" novalidate data-testid="makeTokenForm">
                        @csrf
                        <div class="mb-3">
                            <label class="form-label required" for="tokenName">What it is for</label>
                            <input type="text" @class(['form-control', 'is-invalid' => $refused?->concerns('name')]) id="tokenName" name="name" value="{{ old('name', '') }}" required maxlength="100" aria-describedby="tokenNameHint tokenNameError">
                            <div class="form-hint" id="tokenNameHint">A token reads your own records and acts for you. It carries none of your roles. At most 100 characters.</div>
                            <x-admin.field-error field="name" id="tokenNameError" />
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
                <form method="post" action="{{ route('admin.sessions.endAll') }}">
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
</x-layouts.admin>
