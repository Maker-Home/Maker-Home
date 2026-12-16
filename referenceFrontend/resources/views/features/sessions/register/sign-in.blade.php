{{--
    The member's side of the registration panel before signing in: the frontend's own sign-in form
    (<x-feature::signIn.sign-in-form>), with Sign in as the soft button, since on the panel the guest's button is the
    main one; then "Send me a sign-in link" and "Forgot your password?", which lead to the pages that
    exist. The form is an ordinary one to /sign-in/password with `returnTo`, the path of the page the
    panel is on, so a sign-in comes back to that page, through the second factor's step where there is one
    (App\Http\Controllers\SignIn\SignInWithPassword). The link's sign-in comes back there too.

    A refusal comes back to the same page: the server's words, which the sign-in kept for this form alone
    (SignInWithPassword::FORM), are drawn above the form, and the form is empty, since nothing typed is
    kept. `id` starts the ids of the fields; `level` is the refusal's heading level.
--}}
@props(['id', 'returnTo', 'level' => 4])
@php
    $refusal = \App\Support\Admin\FormFaults::fromSession(app(\Illuminate\Contracts\Session\Session::class))
        ->refusalFor(\App\Http\Controllers\SignIn\SignInWithPassword::FORM);
    $local = \App\Support\LocalPath::is($returnTo);
@endphp
<x-feature::signIn.sign-in-form :id="$id" :return-to="$local ? $returnTo : null" :refusal="$refusal" :level="$level" :testid="$id" soft />
<div class="mh-register__after">
    <a href="{{ $local ? route('signIn.linkRequest.show', ['returnTo' => $returnTo], false) : route('signIn.linkRequest.show', [], false) }}">Send me a sign-in link</a>
    <a href="/sign-in/reset">Forgot your password?</a>
</div>
