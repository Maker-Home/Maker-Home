{{--
    The registration panel: two sides with a line between them, the guest's on the left (`guest`, a slot)
    and the member's on the right (`member`, a slot), each an <x-register.side>. On a wide screen the two
    stand side by side with the line upright and "or" on it; on a phone the guest's side is above the
    member's, the line lies across with "or" on it, and a link at the top, "I am a member: sign in", jumps
    down to the member's side. It is drawn with the kit's own classes and needs no script.

    For a person signed in (`signedIn`; read from the session where it is not given) only the member's
    side is drawn, with no line and no link: the member's side then holds what a member registers with,
    and never a sign-in form. The member's side, before signing in, holds <x-register.sign-in>, the
    frontend's own sign-in, which comes back to the page the panel is on.

    `id` names the panel and starts the ids under it (the member's side is `{id}Member`); `label` is its
    name for a screen reader; `testid` names it for the tests.
--}}
@props(['id', 'label', 'signedIn' => null, 'testid' => 'register', 'guest' => null, 'member'])
@php
    $signedIn = $signedIn ?? app(\App\Services\SignIn\SignedInSession::class)->isSignedIn();
    $twoSides = ! $signedIn && $guest !== null && trim((string) $guest) !== '';
@endphp
<div {{ $attributes->class(['mh-register', 'row', 'g-0', 'mh-register--one' => ! $twoSides]) }} id="{{ $id }}" role="group" aria-label="{{ $label }}" data-testid="{{ $testid }}">
    @if ($twoSides)
        <p class="mh-register__jump col-12 d-lg-none px-3 pt-3 mb-0">
            <a href="#{{ $id }}Member" data-testid="{{ $testid }}Jump">I am a member: sign in</a>
        </p>
        <div class="mh-register__side col-12 col-lg p-3 p-lg-4" data-testid="{{ $testid }}Guest">
            {{ $guest }}
        </div>
        <div class="mh-register__rule col-12 col-lg-auto">
            <div class="hr-text mx-3 d-lg-none">or</div>
            <div class="d-none d-lg-flex flex-column align-items-center h-100 py-4">
                <span class="vr flex-fill"></span>
                <span class="badge badge-outline text-secondary my-2">or</span>
                <span class="vr flex-fill"></span>
            </div>
        </div>
    @endif
    <div class="mh-register__side col-12 col-lg p-3 p-lg-4" id="{{ $id }}Member" data-testid="{{ $testid }}Member">
        {{ $member }}
    </div>
</div>
