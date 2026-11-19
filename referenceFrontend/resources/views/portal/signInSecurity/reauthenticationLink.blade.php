{{--
    The form that emails a link to give the page's reauthentication, where the ways `beginReauthentication` answered
    include one (App\Http\Controllers\Portal\SignInSecurity\SendReauthenticationLink). It is apart from the change's
    own form and carries the reauthentication's id alone, never a field of the change. No link is offered where the
    reauthentication also asks the password in use: a person who has a password changes it, or their sign-in address,
    only with it (SEC-59). It is a step of signing in, so it is a page of its own and is never sent in place
    (docs/codingStandards.md, Pages). $reauthentication is the reauthentication, $action where the form posts.
--}}
@php($linkOffered = ! $reauthentication->passwordInUse && (in_array(\App\ApiClient\AuthenticationWay::EmailedLink, $reauthentication->ways, true) || in_array('emailedLink', $reauthentication->ways, true)))
@if ($linkOffered)
    <section class="mt-4" aria-labelledby="reauthenticationLinkTitle">
        <h3 class="h4" id="reauthenticationLinkTitle">With a link sent to your email</h3>
        <p>We will email you a link. Open it in this browser and press Confirm. This page then opens again, and you can make your change.</p>
        <form method="post" action="{{ $action }}" data-mh-page>
            @csrf
            <input type="hidden" name="{{ \App\Support\Portal\ReauthenticationAnswer::REAUTHENTICATION_FIELD }}" value="{{ $reauthentication->id }}">
            <button type="submit" class="btn btn-outline-primary">Email me a link</button>
        </form>
    </section>
@endif
