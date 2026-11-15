{{--
    The frontend's own sign-in form with a password (App\Http\Controllers\SignIn\SignInWithPassword): the
    email address, the password and Sign in, posted to /signIn/password as an ordinary form. The sign-in
    page draws it, and so does the member's side of the registration panel (<x-register.sign-in>). The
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
    panel; the sign-in page keeps the main one.
--}}
@props(['id', 'address' => '', 'returnTo' => null, 'refusal' => null, 'testid' => null, 'level' => 3, 'soft' => false])
@php
    $heading = 'h'.max(2, min(6, (int) $level));
    $fieldWords = $refusal === null ? [] : array_values(array_unique(array_filter($refusal->fields, static fn (string $words): bool => $words !== $refusal->message)));
@endphp
@if ($refusal !== null)
    <div class="alert alert-danger" role="alert" data-testid="signInError" data-code="{{ $refusal->code }}">
        <{{ $heading }} class="alert-title h4">{{ $refusal->message }}</{{ $heading }}>
        @if ($fieldWords !== [])
            <ul class="mb-0">
                @foreach ($fieldWords as $fieldMessage)
                    <li>{{ $fieldMessage }}</li>
                @endforeach
            </ul>
        @endif
    </div>
@endif
<form method="post" action="{{ route('signIn.password') }}"@if ($testid !== null) data-testid="{{ $testid }}"@endif>
    @csrf
    @if ($returnTo !== null && \App\Support\LocalPath::is($returnTo))
        <input type="hidden" name="returnTo" value="{{ $returnTo }}">
    @endif
    <div class="mb-3">
        <label class="form-label" for="{{ $id }}Address">Email address</label>
        <input type="text" class="form-control" id="{{ $id }}Address" name="address" value="{{ $address }}" required autocomplete="username" autocapitalize="none" spellcheck="false">
    </div>
    <div class="mb-3">
        <label class="form-label" for="{{ $id }}Password">Password</label>
        <input type="password" class="form-control" id="{{ $id }}Password" name="password" value="" required autocomplete="current-password">
    </div>
    <button type="submit" class="btn {{ $soft ? 'mh-btn--soft' : 'btn-primary' }} w-100">Sign in</button>
</form>
