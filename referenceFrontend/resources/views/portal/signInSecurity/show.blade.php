{{--
    How the person signs in (App\Http\Controllers\Portal\SignInSecurity\ShowSignInSecurity), the first tab
    of the strip the sign-in and security pages share, and the one page of everything about it. Top to
    bottom: the done line, and the warning that a set-up is due, said of an admin role to a person who
    holds one and of taking a class's attendance to one who only teaches; the card Your sign-in, the email
    they sign in with and the password, each with its own button to the page that changes it; the card
    Second factors, with the buttons that add an authenticator app and a passkey or security key, and one
    table, which stacks on a phone, of every second factor they have, apps first, each with Remove; the card
    Recovery codes, counted, with the button that makes new ones once they have a second factor; and
    Continue, only while a sign-in waits for the set-up ($continues).

    Each press here may ask the person to confirm it is them, and each holds or ends a way to sign in, so
    none acts in place: adding an app and making new recovery codes each answer with a secret shown once
    (data-mh-shown-once); adding a passkey answers the step that names it, and Remove ends a way to sign in
    (data-mh-page). A refusal of an add or a remove is drawn at the top of the card of second factors. The
    button that adds a passkey carries no field, but after a refused registration it carries the name the
    person typed, kept for the next try. Where the request came to an address that is a number, the
    sentence that passkeys do not work there stands beside that button ($numberAddress). No secret and no
    code is on this page. Its tab draws the page again in place, its head, the strip and all under it.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    $shownPage = \App\Http\Controllers\Portal\SignInSecurity\ShowSignInSecurity::class;
    $addAppForm = \App\Http\Controllers\Portal\SecondFactors\BeginAuthenticatorSetUp::FORM;
    $removeAppForm = \App\Http\Controllers\Portal\SecondFactors\RemoveAuthenticator::FORM;
    $addPasskeyForm = \App\Http\Controllers\Portal\Passkeys\BeginPasskey::FORM;
    $removePasskeyForm = \App\Http\Controllers\Portal\Passkeys\RemovePasskey::FORM;
    $codesForm = \App\Http\Controllers\Portal\SecondFactors\MakeRecoveryCodes::FORM;
    $factorsRefusal = $faults->refusalFor($addAppForm) ?? $faults->refusalFor($addPasskeyForm) ?? $faults->refusalFor($removeAppForm) ?? $faults->refusalFor($removePasskeyForm);
    $keptName = $faults->form === $addPasskeyForm ? (string) old('name', '') : '';
    $hasFactor = $factors->authenticators !== [] || $factors->passkeys !== [];
    $codesLeft = $factors->unusedRecoveryCodes;
@endphp
<x-layouts.portal :title="$shownPage::TITLE">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="$shownPage::TITLE" part="tabHead" />
    <x-kept-line :of="\App\Services\Portal\SecurityForms::NEXT" testid="signInNext" />
    @include('portal.security.tabs')
    <x-tab-panel>
    <div id="{{ \App\Http\Controllers\Portal\SignInSecurity\ShowSignInSecurity::SET_UP_DUE }}" data-mh-part>
        @if ($factors->setUpDue)
            @if (app(\App\Services\Admin\CurrentPerson::class)->hasRolePermission())
                <x-alert tone="warning" data-testid="setUpDue">You have an admin role. Your admin access starts once you set up a second factor: add an authenticator app or a passkey or security key below.</x-alert>
            @else
                <x-alert tone="warning" data-testid="setUpDue">You teach a class. You need a second factor to take its attendance: add an authenticator app or a passkey or security key below.</x-alert>
            @endif
        @endif
    </div>

    <section id="{{ \App\Http\Controllers\Portal\SignInSecurity\ShowSignInSecurity::SIGN_IN }}" data-mh-part class="card mb-3" aria-labelledby="signInSecurityTitle" data-testid="signInSecurity">
        <div class="card-header"><h2 class="card-title" id="signInSecurityTitle">Your sign-in</h2></div>
        <div class="list-group list-group-flush">
            <div class="list-group-item">
                <div class="row align-items-center g-2">
                    <div class="col-12 col-sm">
                        <div class="fw-bold">Email</div>
                        <div class="text-secondary text-break" data-testid="signInAddress">{{ $security->signInAddress ?? 'None' }}</div>
                    </div>
                    <div class="col-12 col-sm-auto">
                        <x-button small :href="route('portal.security.signInAddress')">Edit email</x-button>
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
                        <x-button small :href="route('portal.security.password')">{{ $security->hasPassword ? 'Edit password' : 'Set a password' }}</x-button>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <section id="{{ \App\Http\Controllers\Portal\SignInSecurity\ShowSignInSecurity::SECOND_FACTORS }}" data-mh-part class="card mb-3" aria-labelledby="secondFactorsTitle" data-testid="secondFactors">
        <div class="card-header flex-wrap gap-2">
            <h2 class="card-title" id="secondFactorsTitle">Second factors</h2>
            <div class="card-actions btn-list">
                <form method="post" action="{{ route('portal.secondFactors.begin') }}" data-mh-shown-once>
                    @csrf
                    <x-button variant="primary" small>Add an authenticator app</x-button>
                </form>
                <form method="post" action="{{ route('portal.security.passkeys.begin') }}" data-mh-page data-testid="addPasskeyForm">
                    @csrf
                    @if ($keptName !== '')
                        <input type="hidden" name="name" value="{{ $keptName }}">
                    @endif
                    <x-button variant="primary" small>Add a passkey or security key</x-button>
                </form>
            </div>
        </div>
        @if ($numberAddress)
            <div class="card-body pb-0"><p class="form-hint mb-0" data-testid="passkeysNumberAddress">Passkeys do not work when a site is opened by its IP address, as now. Open the site by its name to add one.</p></div>
        @endif
        @if ($factorsRefusal !== null)
            <div class="card-body pb-0"><x-refusal :refusal="$factorsRefusal" /></div>
        @endif
        @if (! $hasFactor)
            <div class="card-body"><x-empty icon="user" testid="noSecondFactors">You have no second factor.</x-empty></div>
        @else
            <x-table label="Your second factors" :headings="['Name', 'Type', 'Added', 'Last used', 'Remove']" actions>
                @foreach ($factors->authenticators as $app)
                    <tr data-testid="authenticator">
                        <td><span class="fw-bold">{{ $app->name }}</span></td>
                        <td>Authenticator app</td>
                        <td>{{ $moments->show($app->createdAt) }}</td>
                        <td>{{ $moments->show($app->lastUsedAt, 'Never') }}</td>
                        <td>
                            <form method="post" action="{{ route('portal.secondFactors.remove', ['authenticatorId' => $app->id]) }}" data-mh-page>
                                @csrf
                                @method('DELETE')
                                <x-button small :of="$app->name">Remove</x-button>
                            </form>
                        </td>
                    </tr>
                @endforeach
                @foreach ($factors->passkeys as $passkey)
                    <tr data-testid="passkey">
                        <td>
                            <span class="fw-bold">{{ $passkey->name }}</span>
                            @unless ($passkey->worksHere)
                                <span class="d-block text-secondary" data-testid="passkeysNotHere">This one only works at {{ $passkey->origin }}, where you created it. It does not work on this site. Remove it if you no longer sign in there.</span>
                            @endunless
                            @if ($passkey->worksHere && ! $passkey->signsIn)
                                <span class="d-block text-secondary" data-testid="passkeySecondFactorOnly">This one works as a second factor only. A passkey you add now signs you in by itself.</span>
                            @endif
                        </td>
                        <td>Passkey or security key</td>
                        <td>{{ $moments->show($passkey->createdAt) }}</td>
                        <td>{{ $moments->show($passkey->lastUsedAt, 'Never') }}</td>
                        <td>
                            <form method="post" action="{{ route('portal.security.passkeys.remove', ['passkeyId' => $passkey->id]) }}" data-mh-page>
                                @csrf
                                @method('DELETE')
                                <x-button small :of="$passkey->name">Remove</x-button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <div class="card-footer">
            <p class="form-hint mb-0">You may be asked to confirm it is you.</p>
        </div>
    </section>

    <section id="{{ \App\Http\Controllers\Portal\SignInSecurity\ShowSignInSecurity::RECOVERY_CODES }}" data-mh-part class="card" aria-labelledby="codesTitle" data-testid="recoveryCodeCount">
        <div class="card-header"><h2 class="card-title" id="codesTitle">Recovery codes</h2></div>
        <div class="card-body">
            @if ($faults->refusalFor($codesForm) !== null)
                <x-refusal :refusal="$faults->refusalFor($codesForm)" />
            @endif
            @if (! $hasFactor)
                <p class="mb-0" data-testid="codesNeedAFactor">Recovery codes come with a second factor. Set one up first.</p>
            @else
                @if ($codesLeft === 0)
                    <p>You have no recovery codes left. Each one works once, in place of your second factor, when you do not have it with you.</p>
                    <p class="fw-bold" data-testid="noRecoveryCodes">Generate new ones now and keep them somewhere safe.</p>
                @else
                    <p>{{ $codesLeft === 1 ? 'You have one recovery code left.' : 'You have '.$codesLeft.' recovery codes left.' }} Each one works once, in place of your second factor, when you do not have it with you.</p>
                @endif
                <form method="post" action="{{ route('portal.secondFactors.makeCodes') }}" data-mh-shown-once>
                    @csrf
                    <p class="form-hint">New codes replace the ones you have, which stop working. If you never saw your codes, generate new ones. You may be asked to confirm it is you. The next page shows the codes once.</p>
                    <x-button>Generate new recovery codes</x-button>
                </form>
            @endif
        </div>
    </section>
    @if ($continues)
        <div class="mt-3">
            <x-button variant="primary" :href="route('portal.secondFactors.done')" testid="secondFactorsDone">Continue</x-button>
        </div>
    @endif
    </x-tab-panel>
</x-layouts.portal>
