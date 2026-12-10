{{--
    Where the person is signed in (App\Http\Controllers\Portal\Security\ShowSecurity), the tab of that name
    in the strip the sign-in and security pages share: each browser they are signed in on, by a short name
    of the browser and its system (App\Support\Portal\DeviceName), when they signed in there and when it
    was last used, with Sign out on each, Sign out here on this browser's; Sign out everywhere, an "are you sure" box (<x-confirm-action>);
    then the phones with their badge (POR-5), each by its name, when it was added and when it was last
    used, with Revoke on each one not revoked; and under them their personal tokens, for their own
    scripts, with Revoke on each and the form that makes one, and above them, for a person who holds a
    role ($holdsRole, from the read of who is calling), that a token does their admin work too. The form's
    hint says what a token can and cannot do (API-18, PRM-14). Each token says what it can do, in the
    words of $choices (App\Support\SignIn\TokenChoiceWords), the server's list of what this person may
    choose. Under the name the form asks what the new token can do: everything, chosen at first, or only
    what is chosen, one select for each area the list gives, in its order, and a box for the admin work;
    an entry the person cannot use now is drawn disabled with why. formFits.js shows the areas only while
    "Only what you choose" is chosen; with script off they always show.
    Each list is a table that stacks on a phone, a page at a time, and a part of the page that its pager
    redraws in place (ShowSecurity::SESSIONS, PHONES and TOKENS), the form that makes a token left out of
    the tokens' part, so what is typed in it stays. A form that signs this browser out is
    marked for the portal's script, which forgets what it kept on the phone as the form is sent. Each
    phone's row and Revoke carry its id for the badge's script, which marks the phone in hand "This phone"
    and forgets its key as its Revoke is sent.
    Sign out on another browser's row and Revoke on a token's row each ask first (<x-confirm-action>) and
    act in place, as the admin's Sign-ins and tokens card does: each redraws its own part, the sessions'
    or the tokens', with a refusal drawn at the top of that part in the API's words; with script off each
    is a form that lands back on this page. Sign out here and Sign out everywhere end this browser's own
    sign-in, so each is a page (docs/codingStandards.md, Pages: signing this browser out): the page's own
    sign-in is gone and the browser goes to the public home page. A phone's Revoke stays a page, marked
    data-mh-page, and Create the token is data-mh-shown-once.
--}}
@use('App\Support\Portal\DeviceName')
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    $sessionsForm = \App\Http\Controllers\Portal\Security\EndSignInSession::FORM;
    $tokensForm = \App\Http\Controllers\Portal\Security\RevokePersonalToken::FORM;
    $phonesForm = \App\Http\Controllers\Portal\Badge\RevokeEnrollment::FORM;
    $makeForm = \App\Http\Controllers\Portal\Security\MakePersonalToken::FORM;
    $maker = \App\Http\Controllers\Portal\Security\MakePersonalToken::class;
    $scopesFault = $faults->fieldFor($makeForm, $maker::SCOPES);
    $typed = $faults->form === $makeForm;
    $choice = $typed ? (string) old($maker::CHOICE, $maker::EVERYTHING) : $maker::EVERYTHING;
    $areasChosen = $typed ? (array) old($maker::AREAS, []) : [];
    $included = $typed ? (array) old($maker::INCLUDE, []) : [];
    $holdsRole = app(\App\Services\Admin\CurrentPerson::class)->holdsRolePermission();
@endphp
<x-layouts.portal :title="\App\Http\Controllers\Portal\Security\ShowSecurity::TITLE">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="\App\Http\Controllers\Portal\Security\ShowSecurity::TITLE" part="tabHead">
        <x-slot:actions>
            <x-confirm-action id="endAll" testid="endAll" label="Sign out everywhere" title="Sign out everywhere?"
                              confirm="Sign out everywhere" keep-label="Stay signed in" :action="route('portal.security.endAll')" method="delete" sign-out>
                <p class="mb-0">You are signed out on every browser and device, this one included. Your badge stops working on every phone. Your personal access tokens keep working. Revoke each one on this page to stop it.</p>
            </x-confirm-action>
        </x-slot:actions>
    </x-page-header>
    @include('portal.security.tabs')
    <x-tab-panel>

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
                        @if ($signInSession->current)
                            <form method="post" action="{{ route('portal.security.end', ['signInSessionId' => $signInSession->id]) }}" data-mh-page data-mh-sign-out>
                                @csrf
                                @method('DELETE')
                                <x-button small :of="'on '.(DeviceName::of($signInSession->device))">Sign out here</x-button>
                            </form>
                        @else
                            <x-confirm-action :id="'endSession-'.$signInSession->id" small label="Sign out" :title="'Sign out on '.DeviceName::of($signInSession->device).'?'" confirm="Sign out" :level="3"
                                              :action="route('portal.security.end', ['signInSessionId' => $signInSession->id])" method="delete"
                                              :target="\App\Http\Controllers\Portal\Security\ShowSecurity::SESSIONS">
                                <p class="mb-0">{{ DeviceName::of($signInSession->device) }} is signed out at once.</p>
                            </x-confirm-action>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-table>
        <x-admin.pager :target="\App\Http\Controllers\Portal\Security\ShowSecurity::SESSIONS" :list="$sessions" :cursor="$sessions->nextCursor" label="More places you are signed in" footer />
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
                                    <x-button small :of="$phone->name">Revoke</x-button>
                                </form>
                            @else
                                <span class="text-secondary">Revoked {{ $moments->show($phone->revokedAt) }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
            <x-admin.pager :target="\App\Http\Controllers\Portal\Security\ShowSecurity::PHONES" :list="$phones" :cursor="$phones->nextCursor" name="phonesCursor" label="More phones with your badge" footer />
        @endif
    </section>

    <section class="card" aria-labelledby="tokensTitle" data-testid="personalTokens">
        <div class="card-header"><h2 class="card-title" id="tokensTitle">Personal access tokens, for your own scripts</h2></div>
        @if ($holdsRole)
            <div class="card-body pb-0"><p class="mb-0" data-testid="tokenRoleLine">You hold an admin role. A token of yours can do your admin work.</p></div>
        @endif
        <div id="{{ \App\Http\Controllers\Portal\Security\ShowSecurity::TOKENS }}" data-mh-part>
            @if ($faults->refusalFor($tokensForm) !== null)
                <div class="card-body pb-0"><x-refusal :refusal="$faults->refusalFor($tokensForm)" /></div>
            @endif
            @if ($tokens->items === [])
                <div class="card-body pb-0">
                    <x-empty icon="code" testid="noTokens">You have created no personal access tokens.</x-empty>
                </div>
            @else
                <x-table label="Your personal access tokens" :headings="['Name', 'Can do', 'Created', 'Last used', 'Expires', 'Revoke']" actions>
                    @foreach ($tokens->items as $personalToken)
                        <tr>
                            <td><span class="fw-bold">{{ $personalToken->name }}</span></td>
                            <td data-testid="tokenCanDo">{{ $choices->say($personalToken->scopes, true) }}</td>
                            <td>{{ $moments->show($personalToken->createdAt) }}</td>
                            <td>{{ $moments->show($personalToken->lastUsedAt) }}</td>
                            <td>{{ $moments->show($personalToken->expiresAt) }}</td>
                            <td>
                                <x-confirm-action :id="'revokeToken-'.$personalToken->id" small label="Revoke" :title="'Revoke '.$personalToken->name.'?'" confirm="Revoke" :level="3"
                                                  :action="route('portal.security.revokeToken', ['personalTokenId' => $personalToken->id])" method="delete"
                                                  :target="\App\Http\Controllers\Portal\Security\ShowSecurity::TOKENS">
                                    <p class="mb-0">Scripts that use it stop working at once.</p>
                                </x-confirm-action>
                            </td>
                        </tr>
                    @endforeach
                </x-table>
                <x-admin.pager :target="\App\Http\Controllers\Portal\Security\ShowSecurity::TOKENS" :list="$tokens" :cursor="$tokens->nextCursor" name="tokensCursor" label="More personal access tokens" footer />
            @endif
        </div>
        <div class="card-body border-top">
            <h3 class="h4" id="makeTokenTitle">Create a personal access token</h3>
            @if ($faults->refusalFor($makeForm) !== null && $scopesFault === null)
                <x-refusal :refusal="$faults->refusalFor($makeForm)" />
            @endif
            <form method="post" action="{{ route('portal.security.makeToken') }}" novalidate data-mh-shown-once data-testid="makeTokenForm" aria-labelledby="makeTokenTitle">
                @csrf
                <x-field :form="$makeForm" :faults="$faults" field="name" id="tokenName" label="Name" width="medium" maxlength="80" autocomplete="off"
                         hint="A personal access token lets your own scripts do anything you can do here, including paying and, if you hold a role, your admin work. It cannot change your password, sign-in email address or second factor, or make tokens or keys. Anyone who has it can do the same until it expires or you revoke it." />
                <fieldset class="mb-3" data-testid="tokenChoice" aria-describedby="tokenChoiceHint{{ $scopesFault !== null ? ' tokenChoiceError' : '' }}">
                    <legend class="form-label">What it can do</legend>
                    <label class="form-check">
                        <input class="form-check-input" type="radio" name="{{ $maker::CHOICE }}" value="{{ $maker::EVERYTHING }}" @checked($choice !== $maker::CHOSEN)>
                        <span class="form-check-label">Everything you can do</span>
                        <span class="form-hint d-block" id="tokenChoiceHint">It can do anything you can do here, including paying and, if you hold a role, your admin work.</span>
                    </label>
                    <label class="form-check">
                        <input class="form-check-input" type="radio" name="{{ $maker::CHOICE }}" value="{{ $maker::CHOSEN }}" @checked($choice === $maker::CHOSEN)>
                        <span class="form-check-label">Only what you choose</span>
                    </label>
                    <div class="ms-4 mt-2" data-mh-shown-when="{{ $maker::CHOICE }}:{{ $maker::CHOSEN }}" data-testid="tokenAreas">
                        @foreach ($choices->areas() as $row)
                            @php
                                $field = 'tokenArea-'.$row['area'];
                                $cannot = array_values(array_filter([$row['read'], $row['change']], static fn (?\App\ApiClient\PersonalTokenScope $entry): bool => $entry !== null && ! $entry->usable))[0] ?? null;
                                $picked = (string) ($areasChosen[$row['area']] ?? '');
                            @endphp
                            <div class="mb-2" data-testid="tokenArea">
                                <label class="form-label mb-0" for="{{ $field }}">{{ $row['name'] }}</label>
                                <div class="form-hint" id="{{ $field }}-hint">{{ $row['meaning'] }}@if ($cannot !== null) <span data-testid="tokenAreaCannot">{{ \App\Support\SignIn\TokenChoiceWords::cannot($cannot) }}</span>@endif</div>
                                <select class="form-select" id="{{ $field }}" name="{{ $maker::AREAS }}[{{ $row['area'] }}]" aria-describedby="{{ $field }}-hint">
                                    <option value="" @selected($picked === '')>No access</option>
                                    @foreach (['read' => 'Read', 'change' => 'Read and change'] as $level => $levelWords)
                                        @if ($row[$level] !== null)
                                            @php($value = \App\Support\SignIn\TokenChoiceWords::valueOf($row[$level]->scope))
                                            <option value="{{ $value }}" @selected($picked === $value && $row[$level]->usable) @disabled(! $row[$level]->usable)>{{ $levelWords }}</option>
                                        @endif
                                    @endforeach
                                </select>
                            </div>
                        @endforeach
                        @foreach ($choices->alone() as $entry)
                            @php($value = \App\Support\SignIn\TokenChoiceWords::valueOf($entry->scope))
                            <label class="form-check mt-2" data-testid="tokenAdminWork">
                                <input class="form-check-input" type="checkbox" name="{{ $maker::INCLUDE }}[]" value="{{ $value }}" aria-describedby="tokenInclude-{{ $value }}-hint" @checked(in_array($value, $included, true) && $entry->usable) @disabled(! $entry->usable)>
                                <span class="form-check-label">{{ $entry->scope === \App\ApiClient\Scope::RolePowers ? 'Include your admin work' : \App\Support\Admin\Words::of($value) }}</span>
                                <span class="form-hint d-block" id="tokenInclude-{{ $value }}-hint">{{ $entry->scope === \App\ApiClient\Scope::RolePowers ? 'What your roles let you do, in the areas chosen above.' : $entry->meaning }}@if (! $entry->usable) {{ $entry->scope === \App\ApiClient\Scope::RolePowers ? 'You hold no role.' : \App\Support\Kit\NoPermission::WORDS }}@endif</span>
                            </label>
                        @endforeach
                    </div>
                    @if ($scopesFault !== null)
                        <div class="invalid-feedback d-block" id="tokenChoiceError" data-testid="tokenChoiceError">{{ $scopesFault }}</div>
                    @endif
                </fieldset>
                <p class="form-hint">You may be asked to confirm it is you. The token is shown once, on the next page.</p>
                <x-button variant="primary">Create the token</x-button>
            </form>
        </div>
    </section>
    </x-tab-panel>
</x-layouts.portal>
