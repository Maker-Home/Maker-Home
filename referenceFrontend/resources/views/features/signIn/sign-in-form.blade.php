{{--
    The frontend's own sign-in form with a password (App\Http\Controllers\SignIn\SignInWithPassword): the
    email address, the password and Sign in, posted to /signIn/password as an ordinary form. The sign-in
    page draws it, and so does the member's side of the registration panel (<x-feature::sessions.register.sign-in>). The
    password field is always drawn empty: nothing typed is kept, and public/assets/modal.js never sends a
    form that holds one.

    `id` starts the ids of its fields, so a page may draw two. `address` is put back in the address field,
    and only where the form is drawn again in answer to the same request. `returnTo` is a path on the
    frontend to come back to once signed in, sent with the form; with it, a refusal goes back to that page
    rather than to the sign-in page. `refusal` is the server's refusal, in its own words, drawn above the
    fields (App\Support\Api\ShownRefusal), its first line a heading of `level`, one under the heading the
    form stands under, and each sentence once: a field's words that repeat the refusal's own are not drawn
    again. `testid` names the form for the tests. `soft` draws Sign in as the soft button
    (`btn mh-btn--soft`), where another button beside the form is the main one, as on the registration
    panel. `secondary` draws it as the kit's secondary button, where a button above the form is the main
    one, as Sign in with a passkey is on the sign-in page. `webauthn` lets the browser offer passkeys in the
    address field's autofill (autocomplete "username webauthn"), where the page asks for one as it loads.

    While a challenge plugin is on, the form draws the check (<x-feature::signIn.check>), read once for the
    page however many sign-in forms it draws, and Sign in waits for it.
--}}
@props(['id', 'address' => '', 'returnTo' => null, 'refusal' => null, 'testid' => null, 'level' => 3, 'soft' => false, 'secondary' => false, 'webauthn' => false])
@php
    $heading = 'h'.max(2, min(6, (int) $level));
    $fieldWords = $refusal === null ? [] : array_values(array_unique(array_filter($refusal->fields, static fn (string $words): bool => $words !== $refusal->message)));
    $check = app(\App\Services\SignIn\SignInChallenges::class)->forPage(request());
@endphp
@if ($refusal !== null)
    <x-alert tone="danger" data-testid="signInError" data-code="{{ $refusal->code }}">
        <{{ $heading }} class="alert-title h4">{{ $refusal->message }}</{{ $heading }}>
        @if ($fieldWords !== [])
            <ul class="mb-0">
                @foreach ($fieldWords as $fieldMessage)
                    <li>{{ $fieldMessage }}</li>
                @endforeach
            </ul>
        @endif
    </x-alert>
@endif
<form method="post" action="{{ route('signIn.password') }}"@if ($testid !== null) data-testid="{{ $testid }}"@endif>
    @csrf
    @if ($returnTo !== null && \App\Support\LocalPath::is($returnTo))
        <input type="hidden" name="returnTo" value="{{ $returnTo }}">
    @endif
    <x-field field="address" :id="$id.'Address'" label="Email address" width="long" :value="$address" required :autocomplete="$webauthn ? 'username webauthn' : 'username'" autocapitalize="none" spellcheck="false" />
    <x-field field="password" :id="$id.'Password'" label="Password" type="password" width="medium" required autocomplete="current-password" />
    <x-feature::signIn.check :check="$check" press="Sign in" />
    <x-button :variant="$soft ? 'soft' : ($secondary ? 'secondary' : 'primary')" class="w-100" :disabled="$check->asked" :data-mh-challenge-send="$check->challenge?->challengeId">Sign in</x-button>
</form>
