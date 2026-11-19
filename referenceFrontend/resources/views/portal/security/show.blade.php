{{--
    Where the person is signed in (App\Http\Controllers\Portal\Security\ShowSecurity), the tab of that name
    in the strip the sign-in and security pages share: each browser they are signed in on, by a short name
    of the browser and its system (App\Support\Portal\DeviceName), when they signed in there and when it
    was last used, with Sign out on each; Sign out everywhere, an "are you sure" box (<x-confirm-action>);
    then the phones with their badge (POR-5), each by its name, when it was added and when it was last
    used, with Revoke on each one not revoked; and under them their personal tokens, for their own
    scripts, with Revoke on each and the form that makes one, and above them, for a person who holds a
    role ($holdsRole, from the read of who is calling), that a token does their admin work too. The form's
    hint says what a token can and cannot do (API-18, PRM-14). The tab Personal tokens leads to that part.
    Each list is a table that stacks on a phone, a page at a time, and a part of the page that its pager
    redraws in place (ShowSecurity::SESSIONS, PHONES and TOKENS), the form that makes a token left out of
    the tokens' part, so what is typed in it stays. A form that signs this browser out is
    marked for the portal's script, which forgets what it kept on the phone as the form is sent. Each
    phone's row and Revoke carry its id for the badge's script, which marks the phone in hand "This phone"
    and forgets its key as its Revoke is sent. Every form here ends a sign-in, a badge or a token, or makes
    a token shown once, so each is a page of its own and never acts in place: Sign out and both Revokes are
    marked data-mh-page, and Create the token data-mh-shown-once.
--}}
@use('App\Support\Portal\DeviceName')
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    $sessionsForm = \App\Http\Controllers\Portal\Security\EndSignInSession::FORM;
    $tokensForm = \App\Http\Controllers\Portal\Security\RevokePersonalToken::FORM;
    $phonesForm = \App\Http\Controllers\Portal\Badge\RevokeEnrollment::FORM;
    $makeForm = \App\Http\Controllers\Portal\Security\MakePersonalToken::FORM;
    $nameFault = $faults->fieldFor($makeForm, 'name');
    $holdsRole = app(\App\Services\Admin\CurrentPerson::class)->holdsRolePermission();
@endphp
<x-layouts.portal :title="\App\Http\Controllers\Portal\Security\ShowSecurity::TITLE">
    <x-page-header :title="\App\Http\Controllers\Portal\Security\ShowSecurity::TITLE">
        <x-slot:actions>
            <x-confirm-action id="endAll" testid="endAll" label="Sign out everywhere" title="Sign out everywhere?"
                              confirm="Sign out everywhere" keep-label="Stay signed in" :action="route('portal.security.endAll')" method="delete" sign-out>
                <p class="mb-0">You are signed out on every browser and device, this one included. Your badge stops working on every phone. Your personal access tokens keep working. Revoke each one on this page to stop it.</p>
            </x-confirm-action>
        </x-slot:actions>
    </x-page-header>
    @include('portal.security.tabs')
    @include('admin.shared.done')

    <section id="{{ \App\Http\Controllers\Portal\Security\ShowSecurity::SESSIONS }}" data-mh-part class="card mb-3" aria-labelledby="sessionsTitle" data-testid="signInSessions">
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
                        <form method="post" action="{{ route('portal.security.end', ['signInSessionId' => $signInSession->id]) }}" data-mh-page @if ($signInSession->current) data-mh-sign-out @endif>
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-outline-danger btn-sm">{{ $signInSession->current ? 'Sign out here' : 'Sign out' }}<span class="visually-hidden"> on {{ DeviceName::of($signInSession->device) }}</span></button>
                        </form>
                    </td>
                </tr>
            @endforeach
        </x-table>
        <x-admin.pager :target="\App\Http\Controllers\Portal\Security\ShowSecurity::SESSIONS" :cursor="$sessions->nextCursor" label="More places you are signed in" footer />
    </section>

    <section id="{{ \App\Http\Controllers\Portal\Security\ShowSecurity::PHONES }}" data-mh-part class="card mb-3" aria-labelledby="badgePhonesTitle" data-testid="badgePhones">
        <div class="card-header"><h2 class="card-title" id="badgePhonesTitle">Phones with your badge</h2></div>
        @if ($faults->refusalFor($phonesForm) !== null)
            <div class="card-body pb-0"><x-refusal :refusal="$faults->refusalFor($phonesForm)" /></div>
        @endif
        @if ($phones->items === [])
            <div class="card-body pb-0">
                <x-empty icon="qrcode" testid="noBadgePhones">No phone has your badge yet. Open the portal on your phone to add it.</x-empty>
            </div>
        @else
            <x-table label="Phones with your badge" :headings="['Phone', 'Added', 'Last used', 'Revoke']" actions>
                @foreach ($phones->items as $phone)
                    <tr data-mh-badge-enrollment="{{ $phone->id }}">
                        <td>
                            <span class="badge bg-info-lt me-1" data-mh-this-phone hidden>This phone</span>
                            <span class="fw-bold">{{ $phone->name }}</span>
                        </td>
                        <td>{{ $moments->show($phone->createdAt) }}</td>
                        <td>{{ $phone->lastUsedAt === null ? 'Not used yet' : $moments->show($phone->lastUsedAt) }}</td>
                        <td>
                            @if ($phone->revokedAt === null)
                                <form method="post" action="{{ route('portal.security.revokeBadgeEnrollment', ['badgeEnrollmentId' => $phone->id]) }}" data-mh-badge-revoke="{{ $phone->id }}" data-mh-page>
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-outline-danger btn-sm">Revoke<span class="visually-hidden"> {{ $phone->name }}</span></button>
                                </form>
                            @else
                                <span class="text-secondary">Revoked {{ $moments->show($phone->revokedAt) }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
            <x-admin.pager :target="\App\Http\Controllers\Portal\Security\ShowSecurity::PHONES" :cursor="$phones->nextCursor" name="phonesCursor" label="More phones with your badge" footer />
        @endif
    </section>

    <section class="card" aria-labelledby="tokensTitle" data-testid="personalTokens">
        <div class="card-header"><h2 class="card-title" id="tokensTitle">Personal access tokens, for your own scripts</h2></div>
        @if ($holdsRole)
            <div class="card-body pb-0"><p class="mb-0" data-testid="tokenRoleLine">You hold an admin role. A token of yours can do your admin work.</p></div>
        @endif
        @if ($faults->refusalFor($tokensForm) !== null)
            <div class="card-body pb-0"><x-refusal :refusal="$faults->refusalFor($tokensForm)" /></div>
        @endif
        <div id="{{ \App\Http\Controllers\Portal\Security\ShowSecurity::TOKENS }}" data-mh-part>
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
                                <form method="post" action="{{ route('portal.security.revokeToken', ['personalTokenId' => $personalToken->id]) }}" data-mh-page>
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-outline-danger btn-sm">Revoke<span class="visually-hidden"> {{ $personalToken->name }}</span></button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </x-table>
                <x-admin.pager :target="\App\Http\Controllers\Portal\Security\ShowSecurity::TOKENS" :cursor="$tokens->nextCursor" name="tokensCursor" label="More personal access tokens" footer />
            @endif
        </div>
        <div class="card-body border-top">
            <h3 class="h4" id="makeTokenTitle">Create a personal access token</h3>
            @if ($faults->refusalFor($makeForm) !== null)
                <x-refusal :refusal="$faults->refusalFor($makeForm)" />
            @endif
            <form method="post" action="{{ route('portal.security.makeToken') }}" novalidate data-mh-shown-once data-testid="makeTokenForm" aria-labelledby="makeTokenTitle">
                @csrf
                <div class="mb-3">
                    <label class="form-label" for="tokenName">Name</label>
                    <input type="text" @class(['form-control', 'is-invalid' => $nameFault !== null]) id="tokenName" name="name"
                           value="{{ $faults->form === $makeForm ? old('name', '') : '' }}" maxlength="80" autocomplete="off"
                           @if ($nameFault !== null) aria-invalid="true" @endif
                           aria-describedby="tokenNameHint{{ $nameFault !== null ? ' tokenNameError' : '' }}">
                    <div class="form-hint" id="tokenNameHint">A personal access token lets your own scripts do anything you can do here, including paying and, if you hold a role, your admin work. It cannot change your password, sign-in email address or second factor, or make tokens or keys. Anyone who has it can do the same until it expires or you revoke it.</div>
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
