{{--
    The hidden field a form of a sign-in page sends the answer to the check in, while its step asks one
    (signIn.challenge); nothing where it asks none.
--}}
@if (($challenge ?? null) !== null)
    <input type="hidden" name="{{ \App\Http\Requests\SignInPages\PageRequest::CHALLENGE_FIELD }}" value="" data-mh-challenge-answer>
@endif
