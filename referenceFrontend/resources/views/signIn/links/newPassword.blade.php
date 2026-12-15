{{--
    The password a set-up link or a reset link sets (App\Http\Controllers\SignIn\Links\ShowNewPassword),
    headed for a first password where $setUp: the least and
    the suggested length where this browser kept them from the link's opening, and one field, always drawn
    empty, and the id of the opening it was drawn for. Whether a password is one the account takes is the
    server's to say. While a challenge plugin is on, the form draws the check (<x-feature::signIn.check>)
    and Set password waits for it.
--}}
@php
    $check = app(\App\Services\SignIn\SignInChallenges::class)->forPage(request());
    $fault = $refusal?->fields['password'] ?? null;
@endphp
@php
    $heading = $setUp ? 'Choose your password' : 'Choose a new password';
@endphp
<x-layouts.public :title="$heading" width="reading">
    <x-page-header :title="$heading" />
    @if ($refusal !== null)
        @include('signIn.links.refusal', ['refusal' => $refusal])
    @endif
    @if ($anotherOpening)
        @include('signIn.links.anotherOpening')
    @endif
    <div class="card">
        <div class="card-body">
            @if ($opened !== null)
                <p data-testid="newPasswordFor">This sets the password of {{ $opened->name }}@if ($opened->signInAddress !== null), {{ $opened->signInAddress }}@endif.</p>
            @endif
            <p id="newPassword-hint">@if ($opened?->minPasswordLength !== null)Use at least {{ $opened->minPasswordLength }} characters.@if ($opened->suggestedPasswordLength !== null) {{ $opened->suggestedPasswordLength }} or more is better.@endif @endif Any characters will do: a few words make a good one.</p>
            <form method="post" action="{{ route('signIn.newPassword.set', [], false) }}" data-testid="newPasswordForm" data-mh-page>
                @csrf
                @if ($opened !== null)
                    <input type="hidden" name="{{ \App\Support\SignIn\OpenedLink::FIELD }}" value="{{ $opened->openingId }}">
                @endif
                <x-field field="password" id="newPassword" label="New password" type="password" width="medium" autocomplete="new-password" required :minlength="$opened?->minPasswordLength"
                         aria-describedby="newPassword-hint" :error="$fault" />
                <x-feature::signIn.check :check="$check" press="Set password" />
                <x-button variant="primary" :disabled="$check->asked" :data-mh-challenge-send="$check->challenge?->challengeId">Set password</x-button>
            </form>
        </div>
    </div>
</x-layouts.public>
