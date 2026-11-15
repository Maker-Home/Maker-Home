{{--
    The member's side of the registration panel before signing in: the frontend's own sign-in form
    (<x-sign-in-form>), then "Send me a sign-in link" and "Forgot your password?", which lead to the pages
    that exist. The form is an ordinary one to /signIn/password with `returnTo`, the path of the page the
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
<x-sign-in-form :id="$id" :return-to="$local ? $returnTo : null" :refusal="$refusal" :level="$level" :testid="$id" />
<p class="mt-3 mb-0 d-flex flex-wrap column-gap-3 row-gap-1">
    <a href="{{ $local ? route('signIn.start', ['returnTo' => $returnTo], false) : route('signIn.start', [], false) }}#withLinkTitle">Send me a sign-in link</a>
    <a href="/signIn/reset">Forgot your password?</a>
</p>
