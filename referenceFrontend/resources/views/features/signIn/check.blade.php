{{--
    The check a sign-in form draws while a challenge plugin is on (App\Services\SignIn\SignInChallenges,
    docs/design.md SEC-15): the challenge (<x-feature::signIn.challenge>) where one can be drawn; where the
    check is asked and none can be, a line that says the form cannot be sent now; nothing where none is
    asked. `check` is the SignInCheck, `press` the form's button, named in the hint.
--}}
@props(['check', 'press'])
@if ($check->challenge !== null)
    <x-feature::signIn.challenge :challenge="$check->challenge" :press="$press" purpose="sign in" />
@elseif ($check->blocked())
    <p class="text-danger" data-testid="challengeUnavailable">The check that you are a person cannot be shown just now, so you can't go on here. Please try again later.</p>
@endif
