{{--
    The nonmember's side of an event's panel, for a visitor (public/events/panel.blade.php), headed "Not a
    member? Register here" and never "guest" (docs/design.md D214), with the nonmember's price on the
    right; then, as $side says (App\Http\Controllers\Public\Events\NonmemberSide):

    - the form, for exactly what the event asks: name and email address; the date of birth where the
      event asks it, and of a parent who brings children; who is coming, where children may come, with a
      row for each child and a button that adds one more; the emergency contact where the event asks it;
      one wide button, "Continue to payment" or "Register" where there is nothing to pay, and one small
      line after. Script hides what the choice of who is coming does not fit (assets/formFits.js); with
      script off every field shows. Where an earlier hold ran out, one sentence above the form says so;
    - the held seats: the title says the seat is held, with until when under it, and the total on the
      right; the email address the confirmation goes to, with "Change it"; each agreement asked, for whom, signed or with "Sign it now", or, for a buyer under 18, that a
      parent or guardian signs it and comes with them, with no button; "Sign it now" opens its own page in the
      panel's window (never a tick), and that it can be signed later; then "Pay" with the amount, or
      "Finish registering" where there is nothing to pay, each with the tick "This address is right"; and
      "Let my seat go";
    - the payment still going through, or the seats that cannot be read now: so, with a link that checks
      again, which assets/checkAgain.js presses by itself after a few seconds;
    - registered: so, what the email holds, and "Register someone else";
    - paid and not given: the server's words, and "Done".

    The refusal of the last press is drawn at the top of the side in the server's words, and what the
    last press did above it. $event is readEvent's answer, $panel its words, $faults what the last press
    left.
--}}
@use('App\Http\Controllers\Public\Events\NonmemberSide')
@use('App\Http\Controllers\Public\Events\StartEventPurchase')
@use('App\Http\Controllers\Public\Events\MemberSide')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $withChildren = StartEventPurchase::ME_AND_CHILDREN.' '.StartEventPurchase::CHILDREN;
    $who = old(StartEventPurchase::WHO_FIELD);
    $who = is_string($who) ? $who : StartEventPurchase::ME;
@endphp
<x-register.side id="eventNonmemberTitle" :title="$side->title()" :line="match ($side->state) { NonmemberSide::FORM => NonmemberSide::LINE, NonmemberSide::HELD => $side->heldUntil, default => null }"
                 :price="$side->state === NonmemberSide::HELD ? $side->total : ($side->state === NonmemberSide::FORM ? $panel->nonmemberPrice : null)" level="2">
    @if ($side->done !== null)
        <div class="alert alert-success" role="status" data-testid="eventNonmemberDone">{{ $side->done }}</div>
    @endif
    @if ($side->notice !== null)
        <div class="alert alert-warning" role="status" data-testid="eventNonmemberNotice">{{ $side->notice }}</div>
    @endif
    @if ($side->refusal !== null)
        <div data-testid="eventNonmemberRefused"><x-refusal :refusal="$side->refusal" /></div>
    @endif
    @if ($side->state === NonmemberSide::FORM)
        <form method="post" action="{{ route('events.purchase', ['eventId' => $event->id]) }}" id="{{ NonmemberSide::START_FORM }}" data-testid="eventPurchaseForm">
            @csrf
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $side->key }}">
            @include('public.events.purchaseField', ['field' => 'name', 'name' => 'name', 'label' => 'Your name', 'autocomplete' => 'name'])
            @include('public.events.purchaseField', ['field' => 'email', 'name' => 'email', 'label' => 'Email address', 'type' => 'email', 'autocomplete' => 'email', 'hint' => 'Your confirmation goes here.'])
            @if ($side->takesChildren)
                <x-choices :name="StartEventPurchase::WHO_FIELD" id="eventWhoComing" label="Who is coming" :value="$who" data-testid="eventWhoComing"
                           :choices="[StartEventPurchase::ME => 'Just me', StartEventPurchase::ME_AND_CHILDREN => 'Me and my children', StartEventPurchase::CHILDREN => 'Only my children']" />
            @endif
            @if ($side->asksDateOfBirth)
                @include('public.events.purchaseField', ['field' => 'dateOfBirth', 'name' => 'dateOfBirth', 'label' => 'Your date of birth', 'type' => 'date', 'autocomplete' => 'bday'])
            @elseif ($side->takesChildren)
                <div data-mh-shown-when="{{ StartEventPurchase::WHO_FIELD }}:{{ $withChildren }}" data-testid="eventParentBirth">
                    @include('public.events.purchaseField', ['field' => 'dateOfBirth', 'name' => 'dateOfBirth', 'label' => 'Your date of birth', 'type' => 'date', 'autocomplete' => 'bday', 'hint' => 'Asked only where you bring children.'])
                </div>
            @endif
            @if ($side->takesChildren)
                <fieldset class="mb-3" data-mh-shown-when="{{ StartEventPurchase::WHO_FIELD }}:{{ $withChildren }}" data-testid="eventChildren">
                    <legend class="form-label">Children coming</legend>
                    <input type="hidden" name="{{ StartEventPurchase::ROWS_FIELD }}" value="{{ $side->childRows }}">
                    @for ($row = 0; $row < $side->childRows; $row++)
                        <div data-testid="eventChild">
                            @include('public.events.purchaseField', ['field' => 'children.'.$row.'.name', 'name' => 'children['.$row.'][name]', 'label' => $side->childRows > 1 ? 'Child '.($row + 1).': name' : 'Child\'s name'])
                            @include('public.events.purchaseField', ['field' => 'children.'.$row.'.dateOfBirth', 'name' => 'children['.$row.'][dateOfBirth]', 'label' => $side->childRows > 1 ? 'Child '.($row + 1).': date of birth' : 'Child\'s date of birth', 'type' => 'date'])
                        </div>
                    @endfor
                </fieldset>
            @endif
            @if ($side->asksEmergencyContact)
                <fieldset class="mb-3" data-testid="eventEmergencyContact">
                    <legend class="form-label">Emergency contact</legend>
                    <p class="form-hint">Who to call if something happens at the class.</p>
                    @include('public.events.purchaseField', ['field' => 'emergencyContact.name', 'name' => 'emergencyContact[name]', 'label' => 'Their name'])
                    @include('public.events.purchaseField', ['field' => 'emergencyContact.phone', 'name' => 'emergencyContact[phone]', 'label' => 'Their phone number', 'type' => 'tel'])
                    @include('public.events.purchaseField', ['field' => 'emergencyContact.relationship', 'name' => 'emergencyContact[relationship]', 'label' => 'How they know you (optional)'])
                </fieldset>
            @endif
            @if (($event->guestLimit ?? 0) > 0)
                @include('public.events.guestsField', ['limit' => $event->guestLimit, 'id' => 'eventPurchaseGuestCount'])
            @endif
            <button type="submit" class="btn btn-primary w-100" data-testid="eventPurchaseButton">{{ $side->paid ? NonmemberSide::CONTINUE_PAID : NonmemberSide::CONTINUE_FREE }}</button>
            <p class="mh-register__after" data-testid="eventPurchaseAfter">{{ $side->paid ? NonmemberSide::AFTER_PAID : NonmemberSide::AFTER_FREE }}</p>
            @if ($side->takesChildren && $side->childRows < NonmemberSide::MOST_CHILDREN)
                <p class="mh-register__after" data-mh-shown-when="{{ StartEventPurchase::WHO_FIELD }}:{{ $withChildren }}">
                    Bringing another child?
                    <button type="submit" class="btn btn-link p-0 align-baseline" name="{{ StartEventPurchase::MORE_FIELD }}" value="1" data-testid="eventAddChild">Add another child</button>
                </p>
            @endif
        </form>
        @if ($side->takesChildren)
            <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        @endif
    @elseif ($side->state === NonmemberSide::HELD)
        @if ($side->addressWords() !== null)
            <div class="mb-3" data-testid="eventPurchaseAddress">
                <p class="mb-2" data-testid="eventPurchaseAddressShown">{{ $side->addressWords() }}</p>
                <form method="post" action="{{ route('events.purchaseAddress', ['eventId' => $event->id, 'purchaseId' => $side->purchaseId]) }}" data-testid="eventPurchaseChangeAddressForm">
                    @csrf
                    <button type="submit" class="btn btn-sm mh-btn--soft" data-testid="eventPurchaseChangeAddress">Change it</button>
                </form>
            </div>
        @endif
        @if ($side->agreements !== [])
            <div class="mb-3" data-testid="eventPurchaseAgreements">
                @if ($side->toSign())
                    <p class="mb-2">{{ NonmemberSide::TO_SIGN_WORDS }}</p>
                @endif
                <ul class="list-unstyled mb-2">
                    @foreach ($side->agreements as $agreement)
                        <li class="d-flex justify-content-between align-items-center gap-2 mb-2" data-testid="eventPurchaseAgreement">
                            @if ($agreement['guardianSigns'] && ! $agreement['signed'])
                                <span data-testid="eventPurchaseAgreementGuardian">{{ NonmemberSide::GUARDIAN_SIGNS_WORDS }}</span>
                            @elseif ($agreement['signed'])
                                <span>{{ $agreement['label'] }}</span>
                                <span class="badge bg-green-lt" data-testid="eventPurchaseAgreementSigned">Signed</span>
                            @else
                                <span>{{ $agreement['label'] }}</span>
                                <a class="btn btn-sm mh-btn--soft" href="{{ $agreement['href'] }}" data-mh-modal>Sign it now</a>
                            @endif
                        </li>
                    @endforeach
                </ul>
                @if ($side->mustSign())
                    <p class="mh-register__after" data-testid="eventPurchaseMustSign">{{ NonmemberSide::MUST_SIGN_WORDS }}</p>
                @elseif ($side->toSign())
                    <p class="mh-register__after" data-testid="eventPurchaseSignLater">{{ NonmemberSide::SIGN_LATER_WORDS }}</p>
                @endif
            </div>
        @endif
        @if (! $side->mustSign())
            @if ($side->paid)
                <form method="post" action="{{ route('events.purchaseCheckout', ['eventId' => $event->id, 'purchaseId' => $side->purchaseId]) }}" data-testid="eventPurchasePay">
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $side->key }}">
                    @if ($side->addressWords() !== null)
                        <label class="form-check mb-3" data-testid="eventPurchaseAddressRight">
                            <input class="form-check-input" type="checkbox" name="{{ NonmemberSide::ADDRESS_RIGHT }}" value="1">
                            <span class="form-check-label">This address is right</span>
                        </label>
                    @endif
                    <button type="submit" class="btn btn-primary w-100" data-testid="eventPurchasePayButton">Pay {{ $side->total }}</button>
                    <p class="mh-register__after">You type your card on the next page.</p>
                </form>
            @else
                <form method="post" action="{{ route('events.purchaseCompletion', ['eventId' => $event->id, 'purchaseId' => $side->purchaseId]) }}" data-testid="eventPurchaseFinish">
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $side->key }}">
                    @if ($side->addressWords() !== null)
                        <label class="form-check mb-3" data-testid="eventPurchaseAddressRight">
                            <input class="form-check-input" type="checkbox" name="{{ NonmemberSide::ADDRESS_RIGHT }}" value="1">
                            <span class="form-check-label">This address is right</span>
                        </label>
                    @endif
                    <button type="submit" class="btn btn-primary w-100" data-testid="eventPurchaseFinishButton">{{ NonmemberSide::FINISH }}</button>
                </form>
            @endif
        @endif
        <form method="post" action="{{ route('events.purchaseCancellation', ['eventId' => $event->id, 'purchaseId' => $side->purchaseId]) }}" class="mt-2" data-testid="eventPurchaseLetGo">
            @csrf
            <button type="submit" class="btn btn-link w-100" data-testid="eventPurchaseLetGoButton">{{ NonmemberSide::LET_GO_BUTTON }}</button>
        </form>
    @elseif ($side->state === NonmemberSide::PAYING || $side->state === NonmemberSide::UNKNOWN)
        <div data-testid="eventNonmemberWaiting" data-mh-check-again="{{ MemberSide::CHECK_AGAIN_SECONDS }}" data-mh-check-again-for="{{ $side->purchaseId ?? $event->id }}" role="status">
            @if ($side->state === NonmemberSide::PAYING)
                <p>{{ MemberSide::PAYING_WORDS }}</p>
            @endif
            <a class="btn mh-btn--soft w-100" href="{{ route('events.event', ['eventId' => $event->id], false) }}" data-testid="eventNonmemberCheckAgain">Check again</a>
        </div>
        <script src="/assets/checkAgain.js?v={{ (int) filemtime(public_path('assets/checkAgain.js')) }}" defer></script>
    @elseif ($side->state === NonmemberSide::DONE)
        <div class="alert alert-success" role="status" data-testid="eventNonmemberRegistered">{{ \App\Http\Controllers\Public\Events\RegisterForEvent::DONE }}</div>
        <p data-testid="eventNonmemberEmail">{{ $side->doneWords() }}</p>
        <form method="post" action="{{ route('events.purchaseDone', ['eventId' => $event->id, 'purchaseId' => $side->purchaseId]) }}" data-testid="eventNonmemberAgainForm">
            @csrf
            <button type="submit" class="btn mh-btn--soft w-100" data-testid="eventNonmemberAgain">{{ NonmemberSide::AGAIN_BUTTON }}</button>
        </form>
    @else
        <p data-testid="eventNonmemberUnfulfilled">{{ $side->reason ?? NonmemberSide::UNFULFILLED_WORDS }}</p>
        <form method="post" action="{{ route('events.purchaseDone', ['eventId' => $event->id, 'purchaseId' => $side->purchaseId]) }}" data-testid="eventNonmemberDoneForm">
            @csrf
            <button type="submit" class="btn mh-btn--soft w-100" data-testid="eventNonmemberDoneButton">{{ NonmemberSide::DONE_BUTTON }}</button>
        </form>
    @endif
</x-register.side>
