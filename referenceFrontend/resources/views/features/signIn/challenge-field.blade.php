{{--
    The hidden field one more form of a page sends the answer to its check in (docs/design.md SEC-15), where
    the check (<x-feature::signIn.check>) is drawn once for several forms, as on the second factor's step;
    public/assets/challenge.js fills it as it fills the check's own. Nothing where no check is drawn.
--}}
@props(['check'])
@if ($check->challenge !== null)
    <input type="hidden" name="{{ \App\Services\Checkout\ChallengePages::FIELD }}" value="" data-mh-challenge-answer="{{ $check->challenge->challengeId }}">
@endif
