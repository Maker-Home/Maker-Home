{{--
    The nonmember's side of an event's panel, for a visitor (public/events/panel.blade.php), headed "Not a
    member? Register here" and never "guest" (docs/design.md D214), with the nonmember's price on the
    right; then, as $side says (App\Http\Controllers\Public\Events\NonmemberSide):

    - the form, for exactly what the event asks: name, the email address typed twice, "Email" and
      "Confirm email", which must match; the date of birth where the
      event asks it; how many people they bring where the event takes them; one wide button, "Continue
      to payment" or "Register" where there is nothing to pay, above it, where there is something to pay,
      the ways to pay offered for the seats' checkout where there is more than one ($side->payChoice,
      <x-pay-with>), and one small line after. Where the event
      takes a child, one line, "Bringing a child?" with "Add a child", and nothing more of children until
      it is pressed (D287); then, above the button, the tick "I am coming too", the parent's date of birth
      where it is not asked already, each child's name and date of birth with "Remove", and "Add another
      child", up to eight. Each of those presses draws the form again on the server, so it needs no
      script; a hidden copy of the main button comes first, so the Enter key presses it and never
      "Remove". Where the form pays and public checkout asks a check, the form draws it (<x-challenge>)
      and both copies of the button are disabled until it answers; so is Pay on the held seats. Where an earlier hold ran out, one sentence above the form says so;
    - the held seats, for a buyer who comes back without having paid: the title says the seat is held, with until when under it, and the total on the
      right; the email address the confirmation goes to, with "Change it"; each agreement asked, for whom, signed or with "Sign it now", or, for a buyer under 18, that a
      parent or guardian signs it and comes with them, with no button; "Sign it now" opens its own page in the
      panel's window (never a tick), and that it can be signed later; each priced line a rule changed,
      with its discounts by the server's words, and a donation added as "Donation: {item name}"; while no
      payment is under way, the discount code (<x-discount-code>) and under it the donation line
      (<x-donation-line>), whose choices and "No donation" act in place as the code does; then "Pay" with the amount, with the ways to pay offered for the
      purchase where there is more than one ($side->payChoice, <x-pay-with>), or
      "Finish registering" where there is nothing to pay; and
      "Let my seat go";
    - the payment still going through, or the seats that cannot be read now: so, with a link that checks
      again; the side is then a part of the page that assets/parts.js reads again by itself after a few
      seconds, a set number of times, and in the panel's modal assets/modal.js reads the panel again;
    - registered: so, what the email holds, and "Register someone else";
    - paid and not given: the server's words, and "Done";
    - the event's waiting list open: "This class is full." where its seats stand full, the email address
      typed twice, "Email" and "Confirm email", and "Join the waiting list"; once joined, the side says so.

    Holding the seats, paying, finishing, letting them go, changing the address, signing an agreement the
    seats ask and starting again are steps of registering and paying, each a page of its own
    (data-mh-page), sent once by the visitor's own press; over the calendar the panel's modal draws their
    answers itself. "Join the waiting list" acts in place on the event's own page: it redraws this side
    (ShowEvent::NONMEMBER_WAITLIST), whose line of what was done then says they are on it, and never
    repeats the address typed. That line is the side's only word that they are on it, so it stays drawn in
    the side and is not marked as the notice, which would take it out of the side; the side is a polite
    live region, which stays across a redraw, so a screen reader hears the line when it is drawn. The
    discount code's Apply and Remove act in place too, on the event's own page and in the calendar's
    panel, redrawing this side (NonmemberSide::PART), whose head then shows the server's new total and
    whose Pay button its amount; their line of what was done is the notice, and a refusal is drawn
    beside the press.

    Any other refusal of the last press is drawn at the top of the side in the server's words, and what the
    last press did above it. $event is readEvent's answer, $panel its words, $faults what the last press
    left. While seats are held, every form that changes the purchase carries its version tag as the side read
    it ($side->etag, App\Support\Admin\RecordTags); a press in place redraws the whole side, so the next
    press carries the tag the change answered.
--}}
@use('App\Http\Controllers\Public\Events\NonmemberSide')
@use('App\Http\Controllers\Public\Events\StartEventPurchase')
@use('App\Http\Controllers\Public\Events\MemberSide')
@use('App\Services\Checkout\PurchaseCheckouts')
@use('App\Support\Admin\IdempotencyKeys')
@php($waiting = $side->state === NonmemberSide::PAYING || $side->state === NonmemberSide::UNKNOWN)
<x-register.side id="eventNonmemberTitle" part="{{ \App\Http\Controllers\Public\Events\NonmemberSide::PART }}" aria-live="polite" :data-mh-read-again="$waiting ? (string) MemberSide::CHECK_AGAIN_SECONDS : null" :data-mh-read-again-for="$waiting ? ($side->purchaseId ?? $event->id) : null" :title="$side->title()" :line="match ($side->state) { NonmemberSide::FORM, NonmemberSide::WAITLIST => NonmemberSide::LINE, NonmemberSide::HELD => $side->heldUntil, default => null }"
                 :price="$side->state === NonmemberSide::HELD ? $side->total : (in_array($side->state, [NonmemberSide::FORM, NonmemberSide::WAITLIST], true) ? $panel->nonmemberPrice : null)" level="2">
    @if ($side->done !== null)
        <div class="alert alert-success" role="status" data-testid="eventNonmemberDone">{{ $side->done }}</div>
    @endif
    @if ($side->notice !== null && $side->state !== NonmemberSide::WAITLIST)
        <div class="alert alert-warning" role="status" data-testid="eventNonmemberNotice">{{ $side->notice }}</div>
    @endif
    @if ($side->refusal !== null)
        <div data-testid="eventNonmemberRefused"><x-refusal :refusal="$side->refusal" /></div>
    @endif
    @if ($side->state === NonmemberSide::WAITLIST)
        @if ($side->notice !== null)
            <p data-testid="eventWaitlistPlace">{{ $side->notice }}</p>
        @endif
        <form method="post" action="{{ route('events.joinWaitlist', ['eventId' => $event->id]) }}" data-mh-target="{{ \App\Http\Controllers\Public\Events\ShowEvent::NONMEMBER_WAITLIST }}" data-testid="eventJoinWaitlist">
            @csrf
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $side->key }}">
            @include('public.events.purchaseField', ['field' => 'email', 'name' => 'email', 'label' => 'Email', 'type' => 'email', 'autocomplete' => 'email'])
            @include('public.events.purchaseField', ['field' => StartEventPurchase::CONFIRM_EMAIL_FIELD, 'name' => StartEventPurchase::CONFIRM_EMAIL_FIELD, 'label' => 'Confirm email', 'type' => 'email', 'autocomplete' => 'email'])
            <button type="submit" class="btn btn-primary w-100">{{ \App\Http\Controllers\Public\Events\WaitlistWords::JOIN }}</button>
        </form>
    @elseif ($side->state === NonmemberSide::FORM)
        <form method="post" action="{{ route('events.purchase', ['eventId' => $event->id]) }}" id="{{ NonmemberSide::START_FORM }}" data-mh-page data-testid="eventPurchaseForm">
            @csrf
            @if ($side->childRows > 0)
                <button type="submit" class="visually-hidden" tabindex="-1" aria-hidden="true" @if ($side->challenge !== null) disabled data-mh-challenge-pay @endif>{{ $side->paid ? NonmemberSide::CONTINUE_PAID : NonmemberSide::CONTINUE_FREE }}</button>
            @endif
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $side->key }}">
            @include('public.events.purchaseField', ['field' => 'name', 'name' => 'name', 'label' => 'Your name', 'autocomplete' => 'name'])
            @include('public.events.purchaseField', ['field' => 'email', 'name' => 'email', 'label' => 'Email', 'type' => 'email', 'autocomplete' => 'email'])
            @include('public.events.purchaseField', ['field' => StartEventPurchase::CONFIRM_EMAIL_FIELD, 'name' => StartEventPurchase::CONFIRM_EMAIL_FIELD, 'label' => 'Confirm email', 'type' => 'email', 'autocomplete' => 'email'])
            @if ($side->asksDateOfBirth)
                @include('public.events.purchaseField', ['field' => 'dateOfBirth', 'name' => 'dateOfBirth', 'label' => 'Your date of birth', 'type' => 'date', 'autocomplete' => 'bday'])
            @endif
            @if (! ($walkIn ?? false) && ($event->guestLimit ?? 0) > 0)
                @include('public.events.guestsField', ['limit' => $event->guestLimit, 'id' => 'eventPurchaseGuestCount'])
            @endif
            @if ($side->takesChildren)
                <input type="hidden" name="{{ StartEventPurchase::ROWS_FIELD }}" value="{{ $side->childRows }}">
            @endif
            @if ($side->takesChildren && $side->childRows > 0)
                <fieldset class="mb-3" data-testid="eventChildren">
                    <legend class="form-label">Children attending</legend>
                    <label class="form-check mb-3" data-testid="eventAttendsToo">
                        <input class="form-check-input" type="checkbox" name="{{ StartEventPurchase::ATTENDS_FIELD }}" value="1" @checked($side->attends)>
                        <span class="form-check-label">{{ NonmemberSide::ATTENDS_TOO }}</span>
                    </label>
                    @unless ($side->asksDateOfBirth)
                        @include('public.events.purchaseField', ['field' => 'dateOfBirth', 'name' => 'dateOfBirth', 'label' => 'Your date of birth', 'type' => 'date', 'autocomplete' => 'bday'])
                    @endunless
                    @for ($row = 0; $row < $side->childRows; $row++)
                        <div data-testid="eventChild">
                            @include('public.events.purchaseField', ['field' => 'children.'.$row.'.name', 'name' => 'children['.$row.'][name]', 'label' => $side->childRows > 1 ? 'Child '.($row + 1).': name' : 'Child\'s name'])
                            @include('public.events.purchaseField', ['field' => 'children.'.$row.'.dateOfBirth', 'name' => 'children['.$row.'][dateOfBirth]', 'label' => $side->childRows > 1 ? 'Child '.($row + 1).': date of birth' : 'Child\'s date of birth', 'type' => 'date'])
                            <p class="mb-3">
                                <button type="submit" class="btn btn-link p-0 align-baseline" name="{{ StartEventPurchase::REMOVE_FIELD }}" value="{{ $row }}" aria-label="{{ NonmemberSide::REMOVE_CHILD }} {{ $side->childRows > 1 ? 'child '.($row + 1) : 'the child' }}" data-testid="eventRemoveChild">{{ NonmemberSide::REMOVE_CHILD }}</button>
                            </p>
                        </div>
                    @endfor
                    @if ($side->childRows < NonmemberSide::MOST_CHILDREN)
                        <button type="submit" class="btn btn-sm mh-btn--soft" name="{{ StartEventPurchase::MORE_FIELD }}" value="1" data-testid="eventAddAnotherChild">{{ NonmemberSide::ADD_ANOTHER_CHILD }}</button>
                    @endif
                </fieldset>
            @endif
            <x-pay-with :choice="$side->payChoice" />
            @if ($side->challenge !== null)
                <x-challenge :challenge="$side->challenge" />
            @endif
            <button type="submit" class="btn btn-primary w-100" @if ($side->challenge !== null) disabled data-mh-challenge-pay @endif data-testid="eventPurchaseButton">{{ $side->paid ? NonmemberSide::CONTINUE_PAID : NonmemberSide::CONTINUE_FREE }}</button>
            <p class="mh-register__after" data-testid="eventPurchaseAfter">{{ $side->paid ? NonmemberSide::AFTER_PAID : NonmemberSide::AFTER_FREE }}</p>
            @if ($side->takesChildren && $side->childRows === 0)
                <p class="mh-register__after" data-testid="eventChildLine">
                    {{ NonmemberSide::CHILD_LINE }}
                    <button type="submit" class="btn btn-link p-0 align-baseline" name="{{ StartEventPurchase::MORE_FIELD }}" value="1" data-testid="eventAddChild">{{ NonmemberSide::ADD_CHILD }}</button>
                </p>
            @endif
        </form>
    @elseif ($side->state === NonmemberSide::HELD)
        @if ($side->addressWords() !== null)
            <div class="mb-3" data-testid="eventPurchaseAddress">
                <p class="mb-2" data-testid="eventPurchaseAddressShown">{{ $side->addressWords() }}</p>
                <form method="post" action="{{ route('events.purchaseAddress', ['eventId' => $event->id, 'purchaseId' => $side->purchaseId]) }}" data-mh-page data-testid="eventPurchaseChangeAddressForm">
                    @csrf
                    <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), NonmemberSide::HELD_FORM, $side->etag)" />
                    <button type="submit" class="btn btn-sm mh-btn--soft" data-testid="eventPurchaseChangeAddress">Change it</button>
                </form>
            </div>
        @endif
        @if ($side->agreements !== [])
            <div class="mb-3" data-testid="eventPurchaseAgreements">
                @if ($side->toSign())
                    <p class="mb-2">{{ $side->toSignWords() }}</p>
                @endif
                <ul class="list-unstyled mb-2">
                    @foreach ($side->agreements as $agreement)
                        <li class="d-flex justify-content-between align-items-center gap-2 mb-2" data-testid="eventPurchaseAgreement">
                            @if ($agreement['guardianSigns'] && ! $agreement['signed'])
                                <span data-testid="eventPurchaseAgreementGuardian">{{ NonmemberSide::guardianSignsWords($agreement) }}</span>
                            @elseif ($agreement['signed'])
                                <span>{{ $agreement['label'] }}</span>
                                <span class="badge bg-green-lt" data-testid="eventPurchaseAgreementSigned">Signed</span>
                            @else
                                <span>{{ $agreement['label'] }}</span>
                                <a class="btn btn-sm mh-btn--soft" href="{{ $agreement['href'] }}" data-mh-modal data-mh-page>Sign it now</a>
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
        @if ($side->lines !== [])
            <ul class="list-unstyled mb-2" data-testid="eventPurchaseLines">
                @foreach ($side->lines as $line)
                    @include('public.purchases.priceLine', ['line' => $line, 'addedDonation' => true])
                @endforeach
            </ul>
        @endif
        @if ($side->code !== null)
            <div class="mb-3">
                <x-discount-code :action="$side->code->action" :applied="$side->code->applied" :target="\App\Http\Controllers\Public\Events\NonmemberSide::PART"
                                 :key="$side->code->key" :refusal="$side->code->refusal" :done="$side->code->done"
                                 :etag="\App\Support\Admin\RecordTags::forForm(request(), NonmemberSide::CODE_FORM, $side->etag)" />
                @if ($side->donation !== null)
                    <x-donation-line :line="$side->donation" :target="\App\Http\Controllers\Public\Events\NonmemberSide::PART"
                                     :etag="\App\Support\Admin\RecordTags::forForm(request(), NonmemberSide::DONATION_FORM, $side->etag)" />
                @endif
            </div>
        @endif
        @if (! $side->mustSign())
            @if ($side->paid)
                <form method="post" action="{{ route('events.purchaseCheckout', ['eventId' => $event->id, 'purchaseId' => $side->purchaseId]) }}" data-mh-page data-testid="eventPurchasePay">
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $side->key }}">
                    <input type="hidden" name="{{ PurchaseCheckouts::SHOWN }}" value="{{ $side->shown }}">
                    <x-pay-with :choice="$side->payChoice" />
                    @if ($side->challenge !== null)
                        <x-challenge :challenge="$side->challenge" />
                    @endif
                    <button type="submit" class="btn btn-primary w-100" @if ($side->challenge !== null) disabled data-mh-challenge-pay @endif data-testid="eventPurchasePayButton">Pay {{ $side->total }}</button>
                </form>
            @else
                <form method="post" action="{{ route('events.purchaseCompletion', ['eventId' => $event->id, 'purchaseId' => $side->purchaseId]) }}" data-mh-page data-testid="eventPurchaseFinish">
                    @csrf
                    <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), NonmemberSide::HELD_FORM, $side->etag)" />
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $side->key }}">
                    <button type="submit" class="btn btn-primary w-100" data-testid="eventPurchaseFinishButton">{{ NonmemberSide::FINISH }}</button>
                </form>
            @endif
        @endif
        <form method="post" action="{{ route('events.purchaseCancellation', ['eventId' => $event->id, 'purchaseId' => $side->purchaseId]) }}" class="mt-2" data-mh-page data-testid="eventPurchaseLetGo">
            @csrf
            <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), NonmemberSide::HELD_FORM, $side->etag)" />
            <button type="submit" class="btn btn-link w-100" data-testid="eventPurchaseLetGoButton">{{ NonmemberSide::LET_GO_BUTTON }}</button>
        </form>
    @elseif ($side->state === NonmemberSide::PAYING || $side->state === NonmemberSide::UNKNOWN)
        <div data-testid="eventNonmemberWaiting" role="status">
            @if ($side->state === NonmemberSide::PAYING)
                <p>{{ MemberSide::PAYING_WORDS }}</p>
            @endif
            <a class="btn mh-btn--soft w-100" href="{{ route('events.event', ['eventId' => $event->id], false) }}" data-testid="eventNonmemberCheckAgain">Check again</a>
        </div>
    @elseif ($side->state === NonmemberSide::DONE)
        <p data-testid="eventNonmemberEmail">{{ $side->doneWords() }}</p>
        <form method="post" action="{{ route('events.purchaseDone', ['eventId' => $event->id, 'purchaseId' => $side->purchaseId]) }}" data-mh-page data-testid="eventNonmemberAgainForm">
            @csrf
            <button type="submit" class="btn mh-btn--soft w-100" data-testid="eventNonmemberAgain">{{ NonmemberSide::AGAIN_BUTTON }}</button>
        </form>
    @else
        <p data-testid="eventNonmemberUnfulfilled">{{ $side->reason ?? NonmemberSide::UNFULFILLED_WORDS }}</p>
        @if ($side->refund !== null)
            <p data-testid="eventNonmemberRefund">{{ $side->refund }}</p>
        @endif
        <form method="post" action="{{ route('events.purchaseDone', ['eventId' => $event->id, 'purchaseId' => $side->purchaseId]) }}" data-mh-page data-testid="eventNonmemberDoneForm">
            @csrf
            <button type="submit" class="btn mh-btn--soft w-100" data-testid="eventNonmemberDoneButton">{{ NonmemberSide::DONE_BUTTON }}</button>
        </form>
    @endif
</x-register.side>
