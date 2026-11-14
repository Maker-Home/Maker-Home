{{--
    The person's own passkeys and security keys (App\Http\Controllers\Portal\Passkeys\ShowPasskeys): each
    with when it was made and last used and a Remove button, one of another address with that address and
    the sentence that it works only there, and the form that begins a new one. Every form works with
    script switched off; making the passkey itself, on the page this one leads to, does not.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    $addForm = \App\Http\Controllers\Portal\Passkeys\ShowPasskeys::ADD_FORM;
    $listForm = \App\Http\Controllers\Portal\Passkeys\ShowPasskeys::LIST_FORM;
    $nameFault = $faults->fieldFor($addForm, 'name');
@endphp
<x-layouts.portal :title="\App\Http\Controllers\Portal\Passkeys\ShowPasskeys::TITLE">
    <div class="page-header d-print-none">
        <h1 class="page-title">Passkeys and security keys</h1>
    </div>
    @if ($faults->done !== null)
        <div class="alert alert-success" role="status" data-testid="done">{{ $faults->done }}</div>
    @endif
    <div class="row row-cards">
        <div class="col-12 col-lg-7">
            <section class="card" aria-labelledby="passkeysTitle" data-testid="passkeys">
                <div class="card-header"><h2 class="card-title" id="passkeysTitle">Your passkeys and security keys</h2></div>
                @if ($faults->refusalFor($listForm) !== null)
                    <div class="card-body pb-0"><x-refusal :refusal="$faults->refusalFor($listForm)" /></div>
                @endif
                <div class="list-group list-group-flush">
                    @forelse ($passkeys as $passkey)
                        <div class="list-group-item" data-testid="passkey">
                            <div class="row align-items-center g-2">
                                <div class="col-12 col-sm">
                                    <div class="fw-bold">{{ $passkey->name }}</div>
                                    <div class="text-secondary">Added {{ $moments->show($passkey->createdAt) }}; last used {{ $moments->show($passkey->lastUsedAt) }}</div>
                                    @unless ($passkey->worksHere)
                                        <div class="text-secondary" data-testid="passkeysNotHere">This one works only on the sign-in pages at {{ $passkey->origin }}, where it was made. It cannot be used here. Remove it if you no longer sign in there.</div>
                                    @endunless
                                </div>
                                <div class="col-12 col-sm-auto">
                                    <form method="post" action="{{ route('portal.security.passkeys.remove', ['passkeyId' => $passkey->id]) }}">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-outline-danger btn-sm">Remove<span class="visually-hidden"> {{ $passkey->name }}</span></button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    @empty
                        <div class="list-group-item">You have no passkeys or security keys yet.</div>
                    @endforelse
                </div>
                <div class="card-footer">
                    <p class="form-hint mb-2">Removing one asks you to prove it is you again.</p>
                    <a href="/portal/security/secondFactors">Back to your second factors</a>
                </div>
            </section>
        </div>
        <div class="col-12 col-lg-5">
            <section class="card" aria-labelledby="addPasskeyTitle">
                <div class="card-header"><h2 class="card-title" id="addPasskeyTitle">Add a passkey or security key</h2></div>
                <div class="card-body">
                    @if ($faults->refusalFor($addForm) !== null)
                        <x-refusal :refusal="$faults->refusalFor($addForm)" />
                    @endif
                    <form method="post" action="{{ route('portal.security.passkeys.begin') }}" novalidate data-testid="addPasskeyForm">
                        @csrf
                        <div class="mb-3">
                            <label class="form-label" for="passkeyName">Name</label>
                            <input type="text" @class(['form-control', 'is-invalid' => $nameFault !== null]) id="passkeyName" name="name"
                                   value="{{ $faults->form === $addForm ? old('name', '') : '' }}" maxlength="100" autocomplete="off"
                                   @if ($nameFault !== null) aria-invalid="true" @endif
                                   aria-describedby="passkeyNameHint{{ $nameFault !== null ? ' passkeyNameError' : '' }}">
                            <div class="form-hint" id="passkeyNameHint">What you will call it, such as the phone or the key it is on.</div>
                            @if ($nameFault !== null)
                                <div class="invalid-feedback" id="passkeyNameError">{{ $nameFault }}</div>
                            @endif
                        </div>
                        <p class="form-hint">Adding one asks you to prove it is you again. It then works on these pages, at this address. You are given new recovery codes with it.</p>
                        @if ($numberAddress)
                            <p class="form-hint" data-testid="passkeysNumberAddress">Browsers refuse passkeys at an address that is a number, as this one is. Open these pages by their name to add one.</p>
                        @endif
                        <button type="submit" class="btn btn-primary">Add a passkey or security key</button>
                    </form>
                </div>
            </section>
        </div>
    </div>
</x-layouts.portal>
