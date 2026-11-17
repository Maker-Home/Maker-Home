{{--
    Where the person is signed in (App\Http\Controllers\Portal\Security\ShowSecurity), the tab of that name
    in the strip the sign-in and security pages share: each browser they are signed in on, by a short name
    of the browser and its system (App\Support\Portal\DeviceName), when they signed in there and when it
    was last used, with Sign out on each; Sign out everywhere, an "are you sure" box (<x-confirm-action>);
    and under them their personal tokens, for their own scripts, with Revoke on each and the form that
    makes one. The tab Personal tokens leads to that part. Each list is a table that stacks on a phone, a
    page at a time. A form that signs this browser out is marked for the portal's script, which forgets
    what it kept on the phone as the form is sent.
--}}
@use('App\Support\Portal\DeviceName')
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    $sessionsForm = \App\Http\Controllers\Portal\Security\EndSignInSession::FORM;
    $tokensForm = \App\Http\Controllers\Portal\Security\RevokePersonalToken::FORM;
    $makeForm = \App\Http\Controllers\Portal\Security\MakePersonalToken::FORM;
    $nameFault = $faults->fieldFor($makeForm, 'name');
@endphp
<x-layouts.portal :title="\App\Http\Controllers\Portal\Security\ShowSecurity::TITLE">
    <x-page-header :title="\App\Http\Controllers\Portal\Security\ShowSecurity::TITLE">
        <x-slot:actions>
            <x-confirm-action id="endAll" testid="endAll" label="Sign out everywhere" title="Sign out everywhere?"
                              confirm="Sign out everywhere" keep-label="Stay signed in" :action="route('portal.security.endAll')" method="delete" sign-out>
                <p class="mb-0">You are signed out on every browser and device, this one included. Your personal access tokens keep working. Revoke each one on this page to stop it.</p>
            </x-confirm-action>
        </x-slot:actions>
    </x-page-header>
    @include('portal.security.tabs')
    @include('admin.shared.done')

    <section class="card mb-3" aria-labelledby="sessionsTitle" data-testid="signInSessions">
        <div class="card-header"><h2 class="card-title" id="sessionsTitle">Browsers and devices</h2></div>
        @if ($faults->refusalFor($sessionsForm) !== null)
            <div class="card-body pb-0"><x-refusal :refusal="$faults->refusalFor($sessionsForm)" /></div>
        @endif
        <x-table label="Where you are signed in" :headings="['Browser', 'Signed in', 'Last used', 'Sign out']" actions>
            @foreach ($sessions->items as $signInSession)
                <tr>
                    <td>
                        @if ($signInSession->current)
                            <span class="badge bg-info-lt me-1">This browser</span>
                        @endif
                        <span class="fw-bold">{{ DeviceName::of($signInSession->device) }}</span>
                    </td>
                    <td>{{ $moments->show($signInSession->firstSeenAt) }}</td>
                    <td>{{ $moments->show($signInSession->lastUsedAt) }}</td>
                    <td>
                        <form method="post" action="{{ route('portal.security.end', ['signInSessionId' => $signInSession->id]) }}" @if ($signInSession->current) data-mh-sign-out @endif>
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-outline-danger btn-sm">{{ $signInSession->current ? 'Sign out here' : 'Sign out' }}<span class="visually-hidden"> on {{ DeviceName::of($signInSession->device) }}</span></button>
                        </form>
                    </td>
                </tr>
            @endforeach
        </x-table>
        <x-admin.pager :cursor="$sessions->nextCursor" label="More places you are signed in" footer />
    </section>

    <section class="card" aria-labelledby="tokensTitle" data-testid="personalTokens">
        <div class="card-header"><h2 class="card-title" id="tokensTitle">Personal access tokens, for your own scripts</h2></div>
        @if ($faults->refusalFor($tokensForm) !== null)
            <div class="card-body pb-0"><x-refusal :refusal="$faults->refusalFor($tokensForm)" /></div>
        @endif
        @if ($tokens->items === [])
            <div class="card-body pb-0">
                <x-empty icon="code" testid="noTokens">You have created no personal access tokens.</x-empty>
            </div>
        @else
            <x-table label="Your personal access tokens" :headings="['Name', 'Created', 'Last used', 'Expires', 'Revoke']" actions>
                @foreach ($tokens->items as $personalToken)
                    <tr>
                        <td><span class="fw-bold">{{ $personalToken->name }}</span></td>
                        <td>{{ $moments->show($personalToken->createdAt) }}</td>
                        <td>{{ $moments->show($personalToken->lastUsedAt) }}</td>
                        <td>{{ $moments->show($personalToken->expiresAt) }}</td>
                        <td>
                            <form method="post" action="{{ route('portal.security.revokeToken', ['personalTokenId' => $personalToken->id]) }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-outline-danger btn-sm">Revoke<span class="visually-hidden"> {{ $personalToken->name }}</span></button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </x-table>
            <x-admin.pager :cursor="$tokens->nextCursor" name="tokensCursor" label="More personal access tokens" footer />
        @endif
        <div class="card-body border-top">
            <h3 class="h4" id="makeTokenTitle">Create a personal access token</h3>
            @if ($faults->refusalFor($makeForm) !== null)
                <x-refusal :refusal="$faults->refusalFor($makeForm)" />
            @endif
            <form method="post" action="{{ route('portal.security.makeToken') }}" novalidate data-testid="makeTokenForm" aria-labelledby="makeTokenTitle">
                @csrf
                <div class="mb-3">
                    <label class="form-label" for="tokenName">Name</label>
                    <input type="text" @class(['form-control', 'is-invalid' => $nameFault !== null]) id="tokenName" name="name"
                           value="{{ $faults->form === $makeForm ? old('name', '') : '' }}" maxlength="80" autocomplete="off"
                           @if ($nameFault !== null) aria-invalid="true" @endif
                           aria-describedby="tokenNameHint{{ $nameFault !== null ? ' tokenNameError' : '' }}">
                    <div class="form-hint" id="tokenNameHint">A personal access token lets your own scripts act as you. It can read and change your own records. It cannot use your admin roles and cannot pay for anything.</div>
                    @if ($nameFault !== null)
                        <div class="invalid-feedback" id="tokenNameError">{{ $nameFault }}</div>
                    @endif
                </div>
                <p class="form-hint">You may be asked to confirm it is you. The token is shown once, on the next page.</p>
                <button type="submit" class="btn btn-primary">Create the token</button>
            </form>
        </div>
    </section>
</x-layouts.portal>
