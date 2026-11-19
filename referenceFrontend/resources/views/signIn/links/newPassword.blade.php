{{--
    The new password a reset link sets (App\Http\Controllers\SignIn\Links\ShowNewPassword): the least and
    the suggested length where this browser kept them from the link's opening, and one field, always drawn
    empty, and the id of the opening it was drawn for. Whether a password is one the account takes is the
    server's to say.
--}}
@php
    $fault = $refusal?->fields['password'] ?? null;
@endphp
<x-layouts.public title="Choose a new password" width="reading">
    <div class="page-header d-print-none">
        <h1 class="page-title">Choose a new password</h1>
    </div>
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
            <form method="post" action="{{ \App\Support\SignIn\LinkPaths::NEW_PASSWORD }}" data-testid="newPasswordForm" data-mh-page>
                @csrf
                @if ($opened !== null)
                    <input type="hidden" name="{{ \App\Support\SignIn\OpenedLink::FIELD }}" value="{{ $opened->openingId }}">
                @endif
                <div class="mb-3">
                    <label class="form-label" for="newPassword">New password</label>
                    <input type="password" @class(['form-control', 'is-invalid' => $fault !== null]) id="newPassword" name="password" value=""
                           autocomplete="new-password" required
                           @if ($opened?->minPasswordLength !== null) minlength="{{ $opened->minPasswordLength }}" @endif
                           @if ($fault !== null) aria-invalid="true" @endif
                           aria-describedby="newPassword-hint{{ $fault !== null ? ' newPassword-error' : '' }}">
                    @if ($fault !== null)
                        <div class="invalid-feedback" id="newPassword-error">{{ $fault }}</div>
                    @endif
                </div>
                <button type="submit" class="btn btn-primary">Set password</button>
            </form>
        </div>
    </div>
</x-layouts.public>
