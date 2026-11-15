{{--
    A person's own second factors (App\Http\Controllers\Portal\SecondFactors\ShowSecondFactors): their
    authenticator apps, each with a button that removes it, their passkeys and security keys counted with
    the way to their own page, how many recovery codes are left, whether a set-up is due, and the buttons
    that add an app and make new codes. Each of those presses asks the person to prove it is them again.
    No secret and no code is on this page.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    $addForm = \App\Http\Controllers\Portal\SecondFactors\BeginAuthenticatorSetUp::FORM;
    $removeForm = \App\Http\Controllers\Portal\SecondFactors\RemoveAuthenticator::FORM;
    $codesForm = \App\Http\Controllers\Portal\SecondFactors\MakeRecoveryCodes::FORM;
    $passkeyCount = count($factors->passkeys);
    $hasFactor = $factors->authenticators !== [] || $passkeyCount > 0;
@endphp
<x-layouts.portal title="Second factors">
    <div class="page-header d-print-none">
        <h1 class="page-title">Second factors</h1>
    </div>
    <div data-testid="secondFactors">
        @include('admin.shared.done')
        @if ($factors->setUpDue)
            <div class="alert alert-warning" role="status" data-testid="setUpDue">You hold a role. Its powers start once you set up a second factor: add an authenticator app here, or a passkey or security key.</div>
        @endif
        <div class="row row-cards">
            <div class="col-12">
                <section class="card" aria-labelledby="appsTitle" data-testid="authenticators">
                    <div class="card-header"><h2 class="card-title" id="appsTitle">Authenticator apps</h2></div>
                    @if ($faults->refusalFor($removeForm) !== null)
                        <div class="card-body pb-0"><x-refusal :refusal="$faults->refusalFor($removeForm)" /></div>
                    @endif
                    <div class="list-group list-group-flush">
                        @forelse ($factors->authenticators as $app)
                            <div class="list-group-item">
                                <div class="row align-items-center g-2">
                                    <div class="col-12 col-sm">
                                        <div class="fw-bold">{{ $app->name }}</div>
                                        <div class="text-secondary">Set up {{ $moments->show($app->createdAt) }}</div>
                                    </div>
                                    <div class="col-12 col-sm-auto">
                                        <form method="post" action="{{ route('portal.secondFactors.remove', ['authenticatorId' => $app->id]) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-outline-danger btn-sm">Remove<span class="visually-hidden"> {{ $app->name }}</span></button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        @empty
                            <div class="list-group-item">You have no authenticator app set up.</div>
                        @endforelse
                    </div>
                    <div class="card-body">
                        @if ($faults->refusalFor($addForm) !== null)
                            <x-refusal :refusal="$faults->refusalFor($addForm)" />
                        @endif
                        <form method="post" action="{{ route('portal.secondFactors.begin') }}">
                            @csrf
                            <p class="form-hint">An app on your phone makes a new code every half minute. Adding one asks you to prove it is you again, and the next page shows what to put into the app.</p>
                            <button type="submit" class="btn btn-primary">Add an authenticator app</button>
                        </form>
                    </div>
                </section>
            </div>
            <div class="col-12 col-lg-6">
                <section class="card" aria-labelledby="passkeysTitle">
                    <div class="card-header"><h2 class="card-title" id="passkeysTitle">Passkeys and security keys</h2></div>
                    <div class="card-body">
                        <p>{{ $passkeyCount === 0 ? 'You have no passkey or security key.' : ($passkeyCount === 1 ? 'You have one passkey or security key.' : 'You have '.$passkeyCount.' passkeys or security keys.') }}</p>
                        <a class="btn btn-outline-primary" href="/portal/security/passkeys">Passkeys and security keys</a>
                    </div>
                </section>
            </div>
            <div class="col-12 col-lg-6">
                <section class="card" aria-labelledby="codesTitle" data-testid="recoveryCodeCount">
                    <div class="card-header"><h2 class="card-title" id="codesTitle">Recovery codes</h2></div>
                    <div class="card-body">
                        @if ($faults->refusalFor($codesForm) !== null)
                            <x-refusal :refusal="$faults->refusalFor($codesForm)" />
                        @endif
                        @if (! $hasFactor)
                            <p data-testid="noRecoveryCodesYet">You have no recovery codes yet. They come with your first second factor: add an authenticator app or a passkey, and the page that follows shows your codes once. Each one works once, in place of your second factor, when you do not have it with you.</p>
                        @else
                            <p>{{ match ($factors->unusedRecoveryCodes) { 0 => 'You have no recovery codes left.', 1 => 'You have one recovery code left.', default => 'You have '.$factors->unusedRecoveryCodes.' recovery codes left.' } }} Each one works once, in place of your second factor, when you do not have it with you.</p>
                            @if ($factors->unusedRecoveryCodes === 0)
                                <p data-testid="noRecoveryCodes">Make new ones now and keep them somewhere safe.</p>
                            @endif
                            <form method="post" action="{{ route('portal.secondFactors.makeCodes') }}">
                                @csrf
                                <p class="form-hint">New codes replace the ones you have, which stop working. If you never saw your codes, make new ones. Making them asks you to prove it is you again, and the next page shows them once.</p>
                                <button type="submit" class="btn btn-outline-primary">Make new recovery codes</button>
                            </form>
                        @endif
                    </div>
                </section>
            </div>
        </div>
        <div class="mt-3">
            <a class="btn btn-primary" href="{{ route('portal.secondFactors.done') }}" data-testid="secondFactorsDone">Done</a>
        </div>
    </div>
</x-layouts.portal>
