{{--
    The signed-in person's sign-in sessions and personal tokens (App\Http\Controllers\Admin\Sessions\ShowSessions),
    each list a page at a time. Signing out everywhere leads, in the page's header, behind an "are you
    sure". Each session is ended from its row, and each token revoked from its row behind an "are you
    sure"; making a token is a form beside the tokens, whose answer is the page that shows the token once.
    On a phone the table stacks. Signing out another device redraws the sign-ins in place, and revoking a
    token the tokens (public/assets/parts.js), each with its box where it has one and the dialog that
    confirms it is you. Sign out everywhere and Sign out here sign this browser out, so each is marked a
    sign-out (data-mh-sign-out), which forgets what this device keeps and names its badge to revoke, and
    is a page of its own; making a token shows its secret once, so it is a page of its own too. Above the
    tokens and the form, a person who holds a role reads that a token does their admin work too, and the
    form's hint says what a token can and cannot do (API-18, PRM-14). Each token says what it can do, in
    the words of $choices (App\Support\SignIn\TokenChoiceWords). A refused press is drawn beside its
    control ($faults): a session's Sign out and a token's Revoke in a line under its row, inside the part it
    redraws, and Create the token's in its form, with its field's words; Sign out everywhere's is the
    page's notice (<x-notices>), since its box is gone once the page is drawn again, and so is a row's
    whose row is no longer on the page (every-refusal).
--}}
@use('App\Http\Controllers\Admin\Sessions\ShowSessions')
@inject('moments', 'App\Services\Admin\OrganizationTime')
<x-notices.from every-refusal />
<x-layouts.admin title="Your sign-ins">
    <x-page-header title="Your sign-ins">Where you are signed in, and the personal access tokens you created.
        <x-slot:actions>
            <x-confirm-action id="endAll" testid="endAll" label="Sign out everywhere" title="Sign out everywhere?" confirm="Sign out everywhere" :action="route('admin.sessions.endAll')" method="delete" sign-out>
                <p class="mb-0">You are signed out on every browser and device, this one included. Your personal access tokens keep working. Revoke each one separately.</p>
            </x-confirm-action>
        </x-slot:actions>
    </x-page-header>
    <section id="sessionsList" data-mh-part class="card mb-3" aria-labelledby="sessionsTitle" data-testid="signInSessions">
        <div class="card-header"><h2 class="card-title" id="sessionsTitle">Where you are signed in</h2></div>
        <x-table label="Where you are signed in" :headings="['Device', 'Signed in', 'Last used', 'Sign out']" actions>
            @foreach ($sessions->items as $signInSession)
                <tr>
                    <td>{{ $signInSession->device }} @if ($signInSession->current)<span class="badge bg-info-lt">This browser</span>@endif</td>
                    <td>{{ $moments->show($signInSession->firstSeenAt) }}</td>
                    <td>{{ $moments->show($signInSession->lastUsedAt) }}</td>
                    <td>
                        @if ($signInSession->current)
                            <form method="post" action="{{ route('admin.sessions.end', ['signInSessionId' => $signInSession->id]) }}" data-mh-sign-out>
                                @csrf
                                @method('DELETE')
                                <x-button small :of="'on '.($signInSession->device)">Sign out here</x-button>
                            </form>
                        @else
                            <form method="post" action="{{ route('admin.sessions.end', ['signInSessionId' => $signInSession->id]) }}" data-mh-target="sessionsList">
                                @csrf
                                @method('DELETE')
                                <x-button small :of="'on '.($signInSession->device)">Sign out</x-button>
                            </form>
                        @endif
                    </td>
                </tr>
                @if ($faults->refusalFor(ShowSessions::endForm($signInSession->id)) !== null)
                    <tr data-testid="endSessionRefused">
                        <td colspan="4" data-label="Sign out">@include('admin.shared.formRefusal', ['form' => ShowSessions::endForm($signInSession->id)])</td>
                    </tr>
                @endif
            @endforeach
        </x-table>
        <x-admin.pager target="sessionsList tokensList" :list="$sessions" :cursor="$sessions->nextCursor" label="Pages of your sign-ins" footer />
    </section>
    @if (app(\App\Services\Admin\CurrentPerson::class)->holdsRolePermission())
        <p class="mb-3" data-testid="tokenRoleLine">You hold an admin role. A token of yours can do your admin work.</p>
    @endif
    <x-grid>
        <x-card title="Personal access tokens" id="tokensTitle" part="tokensList" flush data-testid="personalTokens">
            @if ($tokens->items === [])
                <div class="card-body"><x-empty testid="noTokens">You have created no personal access tokens.</x-empty></div>
            @else
                <x-table label="Your personal access tokens" :headings="['Name', 'Can do', 'Created', 'Last used', 'Expires', 'Revoke']" actions>
                    @foreach ($tokens->items as $personalToken)
                        <tr>
                            <td>{{ $personalToken->name }}</td>
                            <td data-testid="tokenCanDo">{{ $choices->say($personalToken->scopes, true) }}</td>
                            <td>{{ $moments->show($personalToken->createdAt) }}</td>
                            <td>{{ $moments->show($personalToken->lastUsedAt, 'Not used yet') }}</td>
                            <td>{{ $moments->show($personalToken->expiresAt, 'No expiration') }}</td>
                            <td>
                                <x-confirm-action :id="'revoke-'.$personalToken->id" small label="Revoke" :title="'Revoke '.$personalToken->name.'?'" confirm="Revoke it" :action="route('admin.sessions.revokeToken', ['personalTokenId' => $personalToken->id])" method="delete" :level="3" target="tokensList">
                                    <p class="mb-0">It stops working immediately.</p>
                                </x-confirm-action>
                            </td>
                        </tr>
                        @if ($faults->refusalFor(ShowSessions::revokeForm($personalToken->id)) !== null)
                            <tr data-testid="revokeTokenRefused">
                                <td colspan="6" data-label="Revoke">@include('admin.shared.formRefusal', ['form' => ShowSessions::revokeForm($personalToken->id)])</td>
                            </tr>
                        @endif
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager target="sessionsList tokensList" :list="$tokens" :cursor="$tokens->nextCursor" name="tokensCursor" label="Pages of the personal access tokens" footer />
        </x-card>
        <x-card title="Create a personal access token" id="makeTokenTitle">
            <form method="post" action="{{ route('admin.sessions.makeToken') }}" novalidate data-mh-shown-once data-testid="makeTokenForm">
                @csrf
                @include('admin.shared.formRefusal', ['form' => ShowSessions::TOKEN_FORM])
                <x-field id="tokenName" field="name" label="Name" width="medium" :value="old('name', '')" required maxlength="100" :error="$faults->fieldFor(ShowSessions::TOKEN_FORM, 'name')"
                         hint="A personal access token lets your own scripts do anything you can do here, including paying and, if you hold a role, your admin work. It cannot change your password, sign-in email address or second factor, or make tokens or keys. Anyone who has it can do the same until it expires or you revoke it. Up to 100 characters." />
                <p class="form-hint">You may be asked to confirm it is you. The token is shown once, on the next page.</p>
                <x-button variant="primary">Create the token</x-button>
            </form>
        </x-card>
    </x-grid>
</x-layouts.admin>
