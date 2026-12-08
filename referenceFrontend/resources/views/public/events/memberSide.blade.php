{{--
    The member's side of an event's panel, for the person signed in (public/events/panel.blade.php), built
    from the same parts in the same order as the kit's sample of it (kit/registerMember.blade.php): the
    head, "Register", "As" and their name, and the price the server says they pay with "member price"
    under it, or, where a discount applied by itself, as for a person with an affiliation ($side->priceNote), the
    quote's total with the discount's words under it and the quote's lines below; then, as $side says (App\Http\Controllers\Public\Events\MemberSide):

    - to register: one form, sent once, with who is attending wherever the server names other people the person may register,
      and where the event offers several pricing levels the option each of them registers as (public.events.levelChoice)
      (public/events/attendees.blade.php), or, for a person on a family account with no date of birth on record, a line asking
      them to add it on their profile, the saved card as the chosen
      row and "Another card" under it, or "Another card" alone where none is saved (typed at the checkout
      page, which comes back here), under it, while "Another card" is chosen, the ways to pay offered for the
      seats' checkout where there is more than one ($side->payChoice, <x-pay-with>, data-mh-shown-when,
      assets/formFits.js), one wide button whose words carry the amount the server quotes for the card, its
      amountDue for everyone ticked when the page was drawn, with "Credit" and "You pay" above the form where some of their credit comes off, the form carrying that amount
      whom it is for back so the press is held to it, and the closing line from the
      terms; for a person let in with an event walk-in code, the amount is the code's read's own, which the
      form carries back, so the press charges the saved card no amount this page did not show; where the server names agreements still to sign, above the button the offer to sign
      them now, each on its own page, which comes back here, or to register and sign later
      (public/events/toSign.blade.php), never a tick; where there is something to pay and no event walk-in code, under the price the
      discount code (<x-discount-code>) and the donation line (<x-donation-line>), whose presses act in
      place and redraw this side (ShowEvent::YOURS), each carrying back who was ticked so the side is
      quoted again for the same people; with a code or a donation kept, the quote's lines, each discount
      under its line and the donation as "Donation: {item name}", then the total, every figure the quote's;
    - registered: the head reads "Your registration" (the panel's mark says "You are registered"), with when and where, Message the instructor where the server says the person may write (portal.registrations.messagesClosed, EVT-46), and "Cancel my registration"
      behind a box that says first what is given back, and, where later registrations rest on it, that it
      cancels them too, with its button saying so (portal.registrations.cancelLinked); the registration's
      lines of what it rests on and what depends on it (portal.registrations.onItsWay); where the server says they may cancel no more,
      that it is too late, and no cancel; while the payment goes through, that sentence and no cancel; straight after registering without having signed, the confirmation reminds them once,
      with the way to sign it, and after it, while the server names anything still to sign, one line,
      "Still to sign:", with each by its title and Sign it (portal/documents/stillToSign.blade.php); where they were marked a no-show, "No-show" or "Excused", and beside it
      Appeal, which opens the portal's appeal (portal/noShows/appeal.blade.php) in the modal and redraws
      this side when it closes, while it may be appealed and no appeal is on file, or the appeal's status;
    - the charge of the last press still being settled: that it is taking longer than usual and nothing
      needs paying again, with a link that checks again; the side is then a part of the page that
      assets/parts.js reads again by itself after a few seconds, a set number of times for the charge;
      with script off the link is pressed by hand;
    - the event full with its waiting list open to them: "This class is full." where its seats stand full,
      and "Join the waiting list" (public/events/waitlistButtons.blade.php), or at an event that waits by
      pricing level one "Join the waiting list for" each sold-out level with a number (EVT-31); where the
      form registers at such an event and some of its levels are sold out, the same buttons under the form;
    - on its waiting list: their place in line, or the seat offered and until when with "Take the seat",
      which goes on as registering does, with who is attending where the server names others, the ways to pay offered for the seat where there is more
      than one, and the quiet "Leave the waiting list" behind an "are you sure"
      box; where everyone waiting is told and a seat is open to them, that the first to sign up has it
      above the form that registers, and "Leave the waiting list" under it; a place in a pricing level's
      list is said with its level and position over the form, which registers at the levels with seats;
    - blocked from registering for missed classes: "Register" drawn disabled, and the server's words under
      it, unless the refusal at the top of the side already says them;
    - a certification the class's course requires that they neither hold nor have on its way: "Register"
      drawn disabled, and the server's words under it, which say where a seat of theirs meets too late (D312);
    - otherwise one sentence: what is missing in the server's words, or that it cannot be told now; and no button. The wait covers the payment of a seat held for another card
      too, while the checkout's charge is settled.

    Registering, which may charge the saved card or go on to the checkout, and canceling, which may give
    money back and changes the panel's mark, facts and side, are pages of their own (data-mh-page): each
    is sent once by the person's own press, and it loads the event's own page again. The buttons of the waiting list act in place
    (public/events/waitlistButtons.blade.php), and so does signing an agreement from here.

    The refusal of the last press is drawn at the top of the side in the server's words, and what the
    last press did above it, unless it only repeats the panel's mark or the side's sentence, so "You are
    registered" is said once, by the mark. While the payment goes through, the head reads "Payment in
    progress", and nothing says they are registered. $event is readEvent's answer, $panel its words, $personName the person's name.
--}}
@use('App\Http\Controllers\Public\Events\MemberSide')
@use('App\Http\Controllers\Portal\NoShows\NoShowAppealForm')
@use('App\Support\Portal\OnItsWayWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyAmount')
<x-register.side id="eventYoursTitle" part="eventYours" :data-mh-read-again="$side->state === MemberSide::WAITING ? (string) MemberSide::CHECK_AGAIN_SECONDS : null" :data-mh-read-again-for="$side->state === MemberSide::WAITING ? ($side->chargeId ?? '') : null" :title="$side->title()" :line="$personName !== null ? 'As '.$personName : null" :price="$side->priceNote !== null && $side->quote !== null ? MoneyAmount::shown($side->quote->total->amount, $side->quote->total->currency) : $panel->yourPrice" :price-note="$side->priceNote ?? ($panel->yourPriceIsMembers ? 'member price' : null)" level="2" :good="$panel->yourFree">
    <x-kept-line :of="\App\Http\Controllers\Portal\Registrations\Cancellations::REFUNDED" testid="refunded" />
    @if ($side->registered() && $side->toSign !== [])
        @if ($side->done !== null)
            @include('public.events.toSign', ['reminder' => true])
        @else
            @include('portal.documents.stillToSign', ['toSign' => $side->toSign, 'inPanel' => true, 'testid' => 'eventStillToSign'])
        @endif
    @endif
    @if ($side->refusal !== null)
        <div data-testid="eventRefused"><x-refusal :refusal="$side->refusal" /></div>
    @endif
    @if ($side->registers() && $side->waitlistWords !== null)
        <p data-testid="eventWaitlistPlace">{{ $side->waitlistWords }}</p>
    @endif
    @if ($side->registers() && $side->quote !== null)
        <ul class="list-unstyled mb-2" data-testid="eventLines">
            @foreach ($side->quote->lines as $line)
                @include('public.purchases.priceLine', ['line' => $line, 'addedDonation' => true])
            @endforeach
        </ul>
        <p class="fw-bold d-flex justify-content-between mb-1" data-testid="eventTotal"><span>Total</span><span>{{ MoneyAmount::shown($side->quote->total->amount, $side->quote->total->currency) }}</span></p>
    @endif
    @if ($side->registers() && $side->walkInCredit !== null)
        <p class="d-flex justify-content-between mb-1" data-testid="eventCredit"><span>Credit</span><span>−{{ $side->walkInCredit[0] }}</span></p>
        <p class="fw-bold d-flex justify-content-between" data-testid="eventDue"><span>You pay</span><span>{{ $side->walkInCredit[1] }}</span></p>
    @endif
    @if ($side->registers() && $side->code !== null)
        <x-discount-code :action="$side->code->action" :applied="$side->code->applied" :target="\App\Http\Controllers\Public\Events\ShowEvent::YOURS"
                         :key="$side->code->key" :refusal="$side->code->refusal" :fields="$side->partyFields()" />
    @endif
    @if ($side->registers() && $side->donation !== null)
        <x-donation-line :line="$side->donation" :target="\App\Http\Controllers\Public\Events\ShowEvent::YOURS" />
    @endif
    @if ($side->registers())
        <form method="post" action="{{ route('events.register', ['eventId' => $event->id]) }}" data-mh-page data-testid="eventRegisterForm">
            @csrf
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $side->key }}">
            @if ($side->walkInAmount !== null)
                <input type="hidden" name="{{ MemberSide::AMOUNT_FIELD }}" value="{{ $side->walkInAmount }}">
            @endif
            @if ($side->shown !== null)
                <input type="hidden" name="{{ MemberSide::SHOWN_FIELD }}" value="{{ $side->shown }}">
                <input type="hidden" name="{{ MemberSide::SHOWN_FOR_FIELD }}" value="{{ $side->shownFor }}">
            @endif
            <div role="group" aria-labelledby="eventYoursTitle">
                @if ($side->who !== [])
                    @include('public.events.attendees', ['who' => $side->who, 'adultsSign' => $side->adultsSign])
                @elseif ($side->askDateOfBirth)
                    <p class="form-hint" data-testid="eventAddDateOfBirth">{{ \Illuminate\Support\Str::before(MemberSide::ADD_DATE_OF_BIRTH, 'your profile') }}<a href="{{ route('portal.profile') }}">your profile</a>{{ \Illuminate\Support\Str::after(MemberSide::ADD_DATE_OF_BIRTH, 'your profile') }}</p>
                @endif
                @if (! ($walkIn ?? false) && ($event->guestLimit ?? 0) > 0)
                    @include('public.events.guestsField', ['limit' => $event->guestLimit, 'id' => 'eventGuestCount'])
                @endif
                @include('public.events.levelChoice', ['event' => $event, 'people' => \App\Http\Controllers\Public\Events\MemberSides::levelPeople($side->who)])
                @if ($side->paid)
                    @php
                        $chosenMethod = old('method');
                        $chosenMethod = $side->method === null || $chosenMethod === MemberSide::ANOTHER ? MemberSide::ANOTHER : MemberSide::SAVED;
                    @endphp
                    <x-choices name="method" id="eventMethod" label="Pay with" stacked
                               :choices="$side->method === null ? [MemberSide::ANOTHER => 'Another card'] : [MemberSide::SAVED => $side->method, MemberSide::ANOTHER => 'Another card']"
                               :value="$chosenMethod" data-testid="eventMethod" />
                    <x-pay-with :choice="$side->payChoice" />
                @endif
                @if ($side->toSign !== [])
                    @include('public.events.toSign', ['reminder' => false])
                @endif
                <x-button variant="primary" testid="eventRegisterButton" class="w-100">{{ $side->button }}</x-button>
                <p class="mh-register__after" data-testid="eventTerms">{{ $side->closing }}</p>
            </div>
        </form>
        @if ($side->waitlistEntryId !== null)
            @include('public.events.waitlistButtons', ['eventId' => $event->id, 'entryId' => $side->waitlistEntryId, 'entryTag' => $side->waitlistEntryTag, 'offered' => false, 'key' => $side->key, 'join' => false])
        @elseif ($side->joinKey !== null)
            <div class="mt-3" data-testid="eventLevelWaitlists">
                @include('public.events.waitlistButtons', ['eventId' => $event->id, 'entryId' => null, 'offered' => false, 'key' => $side->joinKey, 'join' => true, 'small' => true, 'levels' => \App\Support\Events\PricingLevelChoices::waitable($event)])
            </div>
        @endif
    @elseif (in_array($side->state, [MemberSide::JOIN, MemberSide::WAITLISTED], true))
        @if ($side->waitlistWords !== null)
            <p data-testid="eventWaitlistPlace">{{ $side->waitlistWords }}</p>
        @endif
        @include('public.events.waitlistButtons', ['eventId' => $event->id, 'entryId' => $side->waitlistEntryId, 'entryTag' => $side->waitlistEntryTag, 'offered' => $side->offered, 'key' => $side->key, 'join' => $side->state === MemberSide::JOIN, 'levels' => $side->state === MemberSide::JOIN ? \App\Support\Events\PricingLevelChoices::waitable($event) : [], 'placeLevelId' => $side->waitlistLevelId, 'payChoice' => $side->payChoice, 'who' => $side->who, 'adultsSign' => $side->adultsSign])
    @elseif ($side->registered())
        @if ($side->registeredLine !== null)
            <p data-testid="eventRegisteredWhen">{{ $side->registeredLine }}</p>
        @endif
        @if ($event->yours?->registration !== null)
            @if ($event->yours->registration->mayMessage)
                <p class="mb-2"><x-button small :href="route('portal.registrations.messages', ['eventRegistrationId' => $event->yours->registration->id])" modal :target="\App\Http\Controllers\Public\Events\ShowEvent::YOURS" testid="messageInstructor">{{ \App\Support\Portal\MessageThread::button($event->yours->registration->messageCount) }}</x-button></p>
            @else
                @include('portal.registrations.messagesClosed', ['open' => false, 'until' => $event->yours->registration->mayMessageUntil])
            @endif
        @endif
        @include('portal.registrations.onItsWay', ['restsOn' => $side->restsOn, 'linked' => $side->linked])
        @if ($side->noShowWords !== null)
            <p data-testid="eventNoShow">{{ $side->noShowWords }}
                @if ($side->appealOffered)
                    <x-button small :href="route('portal.noShowAppeal.show', ['eventRegistrationId' => $side->registrationId, NoShowAppealForm::FROM => NoShowAppealForm::FROM_EVENT, NoShowAppealForm::EVENT => $event->id])" modal :target="\App\Http\Controllers\Public\Events\ShowEvent::YOURS" testid="eventAppeal" class="ms-2">Appeal</x-button>
                @elseif ($side->appealStatus !== null)
                    <span class="d-block text-secondary" data-testid="eventAppealStatus">{{ $side->appealStatus }}</span>
                @endif
            </p>
        @endif
        @if ($side->state === MemberSide::PAYING)
            <p class="mb-0" data-testid="eventPaying">{{ $side->sentence() }}</p>
        @elseif (! $side->cancels())
            <p class="mb-0" data-testid="eventTooLate">{{ MemberSide::TOO_LATE_WORDS }}</p>
        @else
            <x-confirm-action id="eventCancel" testid="eventCancel" label="Cancel my registration" title="Cancel your registration?"
                              :confirm="$side->linkedCancel['linked'] === [] ? 'Cancel my registration' : OnItsWayWords::button($side->linkedCancel['linked'])" keep-label="Keep my registration" :keep="route('events.event', ['eventId' => $event->id], false)"
                              :action="route('events.cancelRegistration', ['eventId' => $event->id, 'eventRegistrationId' => $side->registrationId])" :open="$side->refusal !== null || $side->linkedCancel['refused']" level="3" page
                              :etag="\App\Support\Admin\RecordTags::forForm(request(), MemberSide::CANCEL_FORM, $side->registrationTag)">
                <x-slot:fields>
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $side->key }}">
                </x-slot:fields>
                <p class="mb-0" data-testid="eventGivenBack">{{ $side->givenBack }}</p>
                @include('portal.registrations.cancelLinked', ['linked' => $side->linkedCancel['linked']])
            </x-confirm-action>
            <p class="mh-register__after" data-testid="eventTerms">{{ $side->closing }}</p>
        @endif
    @elseif ($side->state === MemberSide::WAITING)
        <div data-testid="eventWaiting" role="status">
            <p>{{ $side->sentence() }}</p>
            <x-button variant="soft" :href="route('events.event', ['eventId' => $event->id], false)" testid="eventCheckAgain" class="w-100">Check again</x-button>
        </div>
    @elseif ($side->state === MemberSide::BLOCKED)
        <x-button variant="primary" testid="eventRegisterButton" class="w-100" type="button" disabled>Register</x-button>
        @if ($side->blockedWords() !== null)
            <p class="mh-register__after" data-testid="eventBlocked">{{ $side->blockedWords() }}</p>
        @endif
    @elseif ($side->state === MemberSide::CERTIFICATION_MISSING)
        <x-button variant="primary" testid="eventRegisterButton" class="w-100" type="button" disabled>Register</x-button>
        <p class="mh-register__after" data-testid="eventMissing">{{ $side->sentence() }}</p>
    @else
        <p class="mb-0" data-testid="eventMissing">{{ $side->sentence() }}</p>
    @endif
</x-register.side>
