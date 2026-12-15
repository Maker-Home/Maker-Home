{{--
    The registration panel: two sides with a line between them, the nonmember's first (`nonmember`, a slot) and
    the member's second (`member`, a slot), each an <x-feature::sessions.register.side>. It goes by its own width, not the
    screen's: from 44rem the two stand side by side with the line upright and "or" in a pill on it;
    narrower, the nonmember's side is above the member's, the line lies across with "or" on it, and a link at
    the top, "I am a member: sign in", jumps down to the member's side. It is drawn with the kit's own
    classes and needs no script.

    For a person signed in (`signedIn`; read from the session where it is not given) only the member's
    side is drawn, with no line and no link: the member's side then holds what a member registers with,
    and never a sign-in form. The member's side, before signing in, holds <x-feature::sessions.register.sign-in>, the
    frontend's own sign-in, which comes back to the page the panel is on.

    `id` names the panel and starts the ids under it (the member's side is `{id}Member`); `label` is its
    name for a screen reader; `testid` names it for the tests, and its sides `{testid}Nonmember` and
    `{testid}Member`, its link `{testid}Jump` and its line `{testid}Rule`. `jump` leaves the link out
    where the panel around it draws its own (<x-feature::sessions.session-panel jump-to>).

    Classes: .mh-register, .mh-register--one, .mh-register__jump, .mh-register__sides, .mh-register__side,
    .mh-register__rule, .mh-register__or.
--}}
@props(['id', 'label', 'signedIn' => null, 'testid' => 'register', 'nonmember' => null, 'member', 'jump' => true])
@php
    $signedIn = $signedIn ?? app(\App\Services\SignIn\SignedInSession::class)->isSignedIn();
    $twoSides = ! $signedIn && $nonmember !== null && trim((string) $nonmember) !== '';
@endphp
<div {{ $attributes->class(['mh-register', 'mh-register--one' => ! $twoSides]) }} id="{{ $id }}" role="group" aria-label="{{ $label }}" data-testid="{{ $testid }}">
    @if ($twoSides && $jump)
        <p class="mh-register__jump">
            <a href="#{{ $id }}Member" data-testid="{{ $testid }}Jump">I am a member: sign in</a>
        </p>
    @endif
    <div class="mh-register__sides">
        @if ($twoSides)
            <div class="mh-register__side" data-testid="{{ $testid }}Nonmember">
                {{ $nonmember }}
            </div>
            <div class="mh-register__rule" data-testid="{{ $testid }}Rule"><span class="mh-register__or">or</span></div>
        @endif
        <div class="mh-register__side" id="{{ $id }}Member" data-testid="{{ $testid }}Member">
            {{ $member }}
        </div>
    </div>
</div>
