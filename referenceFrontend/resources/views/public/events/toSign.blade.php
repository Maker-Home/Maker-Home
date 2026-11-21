{{--
    What the member's side of an event's panel offers to sign (public/events/memberSide.blade.php), from
    $side->toSign, each agreement the server names as still to sign, in its order
    (App\Http\Controllers\Public\Events\MemberSide). One alone is drawn as the liability waiver always was
    (<x-register.waiver>), in the waiver's words, or in the same words by the agreement's title. More than
    one: "Before the class, sign:" and each by its title with Sign it, each opening its own page, which
    comes back to this side, in the panel's modal over the calendar and in the modal over the event's own
    page (ShowEvent::YOURS), as the nonmember's side draws the agreements of a purchase. Nothing is ever a
    tick, and the side's button that registers does not depend on it (docs/design.md AGR-5). $reminder is
    true for the confirmation's reminder, which offers the links alone, with no line on signing later.
--}}
@use('App\Http\Controllers\Public\Events\MemberSide')
@if (count($side->toSign) === 1)
    @if ($reminder)
        <x-register.waiver :href="$side->toSign[0]['href']" :sentence="$side->oneToSignWords(true)" :button="false" data-testid="eventWaiverReminder" />
    @else
        <x-register.waiver :href="$side->toSign[0]['href']" :sentence="$side->oneToSignWords(false)" :after="MemberSide::SIGN_LATER_WORDS" data-testid="eventWaiver" />
    @endif
@else
    <div class="mb-3" data-testid="{{ $reminder ? 'eventToSignReminder' : 'eventToSign' }}">
        <p class="mb-2">{{ $reminder ? MemberSide::REMINDER_MANY_WORDS : MemberSide::TO_SIGN_MANY_WORDS }}</p>
        <ul class="list-unstyled mb-2">
            @foreach ($side->toSign as $sign)
                <li class="d-flex justify-content-between align-items-center gap-2 mb-2" data-testid="eventToSignItem">
                    <span>{{ $sign['title'] }}</span>
                    <a class="btn btn-sm mh-btn--soft" href="{{ $sign['href'] }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Public\Events\ShowEvent::SIGNED }}">Sign it<span class="visually-hidden"> {{ $sign['title'] }}</span></a>
                </li>
            @endforeach
        </ul>
        @unless ($reminder)
            <p class="mh-register__after">{{ MemberSide::SIGN_MANY_LATER_WORDS }}</p>
        @endunless
    </div>
@endif
