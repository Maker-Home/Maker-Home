{{--
    A person's own second factors (App\Http\Controllers\Portal\SecondFactors\ShowSecondFactors), under the
    tab How you sign in. The page leads with its two actions, adding an authenticator app and adding a
    passkey or security key. Under them: whether a set-up is due, said of an admin role to a person who
    holds one and of taking a class's attendance to one who only teaches, their authenticator apps, each with a
    button that removes it, their passkeys and security keys by name with the way to their own page, and
    their recovery codes, counted, with the button that makes new ones once they have a second factor.
    Each of those presses may ask the person to confirm it is them. Continue is drawn only while a sign-in
    waits for the set-up ($continues), and goes on to the page it kept. No secret and no code is on this
    page. Each form is a page of its own and never acts in place: adding an app and making new recovery
    codes each answer with a secret shown once (data-mh-shown-once), and removing an app ends a way to
    sign in (data-mh-page).
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    $addForm = \App\Http\Controllers\Portal\SecondFactors\BeginAuthenticatorSetUp::FORM;
    $removeForm = \App\Http\Controllers\Portal\SecondFactors\RemoveAuthenticator::FORM;
    $codesForm = \App\Http\Controllers\Portal\SecondFactors\MakeRecoveryCodes::FORM;
    $hasFactor = $factors->authenticators !== [] || $factors->passkeys !== [];
    $codesLeft = $factors->unusedRecoveryCodes;
@endphp
<x-layouts.portal title="Second factors">
    <x-page-header title="Second factors">
        <x-slot:actions>
            <form method="post" action="{{ route('portal.secondFactors.begin') }}" data-mh-shown-once>
                @csrf
                <button type="submit" class="btn btn-primary">Add an authenticator app</button>
            </form>
            <a class="btn btn-outline-primary" href="{{ route('portal.security.passkeys') }}">Add a passkey or security key</a>
        </x-slot:actions>
    </x-page-header>
    @include('portal.security.tabs')
    <div data-testid="secondFactors">
        @include('admin.shared.done')
        @if ($faults->refusalFor($addForm) !== null)
            <x-refusal :refusal="$faults->refusalFor($addForm)" />
        @endif
        @if ($factors->setUpDue)
            @if (app(\App\Services\Admin\CurrentPerson::class)->holdsRolePermission())
                <div class="alert alert-warning" role="status" data-testid="setUpDue">You have an admin role. Your admin access starts once you set up a second factor: add an authenticator app here, or a passkey or security key.</div>
            @else
                <div class="alert alert-warning" role="status" data-testid="setUpDue">You teach a class. You need a second factor to take its attendance: add an authenticator app here, or a passkey or security key.</div>
            @endif
        @endif
        <x-grid>
            <x-card title="Authenticator apps" id="appsTitle" testid="authenticators" flush>
                @if ($faults->refusalFor($removeForm) !== null)
                    <div class="card-body pb-0"><x-refusal :refusal="$faults->refusalFor($removeForm)" /></div>
                @endif
                @if ($factors->authenticators === [])
                    <div class="card-body"><x-empty icon="user" testid="noAuthenticators">You have no authenticator app set up.</x-empty></div>
                @else
                    <x-table label="Your authenticator apps" :headings="['Name', 'Set up', 'Remove']" actions>
                        @foreach ($factors->authenticators as $app)
                            <tr>
                                <td><span class="fw-bold">{{ $app->name }}</span></td>
                                <td>{{ $moments->show($app->createdAt) }}</td>
                                <td>
                                    <form method="post" action="{{ route('portal.secondFactors.remove', ['authenticatorId' => $app->id]) }}" data-mh-page>
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-outline-danger btn-sm">Remove<span class="visually-hidden"> {{ $app->name }}</span></button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <div class="card-footer">
                    <p class="form-hint mb-0">An app on your phone shows a new code every 30 seconds. You may be asked to confirm it is you. The next page shows how to set up the app.</p>
                </div>
            </x-card>

            <x-card title="Passkeys and security keys" id="passkeysTitle" testid="passkeysCount" flush>
                @if ($factors->passkeys === [])
                    <div class="card-body"><x-empty icon="user" testid="noPasskeys">You have no passkey or security key.</x-empty></div>
                @else
                    <ul class="list-group list-group-flush">
                        @foreach ($factors->passkeys as $passkey)
                            <li class="list-group-item">
                                <span class="fw-bold">{{ $passkey->name }}</span>
                                @unless ($passkey->worksHere)
                                    <span class="d-block text-secondary">Only works at {{ $passkey->origin }}</span>
                                @endunless
                            </li>
                        @endforeach
                    </ul>
                @endif
                <div class="card-footer">
                    <a class="btn btn-outline-primary btn-sm" href="{{ route('portal.security.passkeys') }}">Manage passkeys and security keys</a>
                </div>
            </x-card>

            <x-card title="Recovery codes" id="codesTitle" testid="recoveryCodeCount">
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
                        <button type="submit" class="btn btn-outline-primary">Generate new recovery codes</button>
                    </form>
                @endif
            </x-card>
        </x-grid>
        @if ($continues)
            <div class="mt-3">
                <a class="btn btn-primary" href="{{ route('portal.secondFactors.done') }}" data-testid="secondFactorsDone">Continue</a>
            </div>
        @endif
    </div>
</x-layouts.portal>
