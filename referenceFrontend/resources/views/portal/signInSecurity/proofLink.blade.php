{{--
    The form that emails a link to give the page's fresh proof, where the ways `beginFreshProof` answered
    include one (App\Http\Controllers\Portal\SignInSecurity\SendProofLink). It is apart from the change's
    own form and carries the proof's id alone, never a field of the change. No link is offered where the
    proof also asks the password in use: a person who has a password changes it, or their sign-in address,
    only with it (SEC-59). $proof is the proof, $action where the form posts.
--}}
@php($linkOffered = ! $proof->passwordInUse && (in_array(\App\ApiClient\ProofWay::EmailedLink, $proof->ways, true) || in_array('emailedLink', $proof->ways, true)))
@if ($linkOffered)
    <section class="mt-4" aria-labelledby="proofLinkTitle">
        <h3 class="h4" id="proofLinkTitle">With a link sent to your email</h3>
        <p>We email you a link. Open it in this browser and press Confirm on the page it opens. This page then opens again, and you send the change from it.</p>
        <form method="post" action="{{ $action }}">
            @csrf
            <input type="hidden" name="{{ \App\Support\Portal\ProofAnswer::PROOF_FIELD }}" value="{{ $proof->id }}">
            <button type="submit" class="btn btn-outline-primary">Email me a link</button>
        </form>
    </section>
@endif
