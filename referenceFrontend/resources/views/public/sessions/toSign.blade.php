{{--
    What the member's side of a session's panel offers to sign (public/sessions/memberSide.blade.php), from
    $side->toSign, each agreement the server names as still to sign, in its order
    (App\Http\Controllers\Public\Sessions\MemberSide). One alone is drawn as an offer of its own
    (<x-feature::sessions.register.to-sign>), in words that name it by its title. More than one: "Before the class, sign:" and each by its title with Sign it, each opening its own page, which
    comes back to this side, in the modal over the session's own page (ShowSession::SIGNED), as the nonmember's side draws the agreements of a purchase. Nothing is ever a
    tick, and the side's button that registers does not depend on it (docs/design.md AGR-5). $reminder is
    true for the confirmation's reminder, which offers the links alone, with no line on signing later.
--}}
@use('App\Http\Controllers\Public\Sessions\MemberSide')
@if (count($side->toSign) === 1)
    @if ($reminder)
        <x-feature::sessions.register.to-sign :href="$side->toSign[0]['href']" :sentence="$side->oneToSignWords(true)" :button="false" data-testid="eventToSignOneReminder" />
    @else
        <x-feature::sessions.register.to-sign :href="$side->toSign[0]['href']" :sentence="$side->oneToSignWords(false)" :after="MemberSide::SIGN_LATER_WORDS" data-testid="eventToSignOne" />
    @endif
@else
    <div class="mb-3" data-testid="{{ $reminder ? 'eventToSignReminder' : 'eventToSign' }}">
        <p class="mb-2">{{ $reminder ? MemberSide::REMINDER_MANY_WORDS : MemberSide::TO_SIGN_MANY_WORDS }}</p>
        <ul class="list-unstyled mb-2">
            @foreach ($side->toSign as $sign)
                <li class="d-flex justify-content-between align-items-center gap-2 mb-2" data-testid="eventToSignItem">
                    <span>{{ $sign['title'] }}</span>
                    <x-button variant="soft" small :href="$sign['href']" :of="$sign['title']" modal :target="\App\Http\Controllers\Public\Sessions\ShowSession::SIGNED">Sign it</x-button>
                </li>
            @endforeach
        </ul>
        @unless ($reminder)
            <p class="mh-register__after">{{ MemberSide::SIGN_MANY_LATER_WORDS }}</p>
        @endunless
    </div>
@endif
