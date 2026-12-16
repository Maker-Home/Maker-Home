{{--
    The nonmember's side of a session's panel, for a visitor (public/sessions/panel.blade.php), headed "Not a
    member? Register here" and never "guest" (docs/design.md D214), with the nonmember's price on the
    right; then, as $side says (App\Http\Controllers\Public\Sessions\NonmemberSide):

    - the form, for exactly what the session asks: name, the email address typed twice, "Email" and
      "Confirm email", which must match; the date of birth where the
      session asks it; how many people they bring where the session takes them; one wide button, "Continue
      to payment" or "Register" where there is nothing to pay, above it, where there is something to pay,
      the ways to pay offered for the seats' checkout where there is more than one ($side->payChoice,
      <x-feature::billing.pay-with>), and one small line after. Where the session
      takes a child, one line, "Bringing a child?" with "Add a child", and nothing more of children until
      it is pressed (D287); then, above the button, the tick "I am coming too", the parent's date of birth
      where it is not asked already, each child's name and date of birth with "Remove", and "+ Add child"
      under them (<x-repeater>, public.events.childRow), which add and remove a row in place, and with
      script off draw the form again on the server; "Add a child" always does. A hidden copy of the main
      button comes first, so the Enter key presses it and never "Remove". Where the form pays and public checkout asks a check, the form draws it (<x-feature::signIn.challenge>)
      and both copies of the button are disabled until it answers; so is Pay on the held seats. Where an earlier hold ran out, one sentence above the form says so;
    - the held seats, for a buyer who comes back without having paid: the title says the seat is held, with until when under it, and the total on the
      right; the email address the confirmation goes to, with "Edit"; each agreement asked, for whom, signed or with "Sign it now", or, for a buyer under 18, that a
      parent or guardian signs it and comes with them, with no button; "Sign it now" opens its own page in the
      dialog over the page (never a tick), and that it can be signed later; each priced line a rule changed,
      with its discounts by the server's words, and a donation added as "Donation: {item name}"; while no
      payment is under way, the discount code (<x-feature::billing.discount-code>) and under it the donation line
      (<x-feature::billing.donation-line>), whose choices and "No donation" act in place as the code does; then "Pay" with the amount, with the ways to pay offered for the
      purchase where there is more than one ($side->payChoice, <x-feature::billing.pay-with>), or
      "Finish registering" where there is nothing to pay; and
      "Let my seat go";
    - the payment still going through, or the seats that cannot be read now: so, with a link that checks
      again; the side is then a part of the page that assets/parts.js reads again by itself after a few
      seconds, a set number of times;
    - registered: so, what the email holds, and "Register someone else";
    - paid and not given: the server's words, and "Done";
    - the session's waiting list open: "This class is full." where its seats stand full, the email address
      typed twice, "Email" and "Confirm email", at a session that waits by pricing level the sold-out level
      whose list is joined (docs/design.md EVT-31), and "Join the waiting list"; once joined, the side says so
      (public.events.visitorWaitlistForm). Where the form registers at a session that waits by pricing level
      and some of its levels are sold out, the same form stands under it, after one line that says so, so a
      visitor joins a sold-out level's list while another level still has seats.

    Holding the seats, paying, finishing, letting them go, changing the address, signing an agreement the
    seats ask and starting again are steps of registering and paying, each a page of its own
    (data-mh-page), sent once by the visitor's own press, which loads the session's own page again. "Join the waiting list" acts in place on the session's own page: it redraws this side
    (ShowSession::NONMEMBER_WAITLIST), whose line of what was done then says they are on it, and never
    repeats the address typed. That line is the side's only word that they are on it, so it stays drawn in
    the side and is not marked as the notice, which would take it out of the side; the side is a polite
    live region, which stays across a redraw, so a screen reader hears the line when it is drawn. The
    discount code's Apply and Remove act in place too, on the session's own page, redrawing this side (NonmemberSide::PART), whose head then shows the server's new total and
    whose Pay button its amount; their line of what was done is the notice, and a refusal is drawn
    beside the press.

    Any other refusal of the last press is drawn at the top of the side in the server's words, and what the
    last press did above it. $session is readSession's answer, $panel its words, $faults what the last press
    left. While seats are held, every form that changes the purchase carries its version tag as the side read
    it ($side->etag, App\Support\Admin\RecordTags); a press in place redraws the whole side, so the next
    press carries the tag the change answered.
--}}
@use('App\Http\Controllers\Public\Sessions\NonmemberSide')
@use('App\Http\Controllers\Public\Sessions\StartSessionPurchase')
@use('App\Http\Controllers\Public\Sessions\MemberSide')
@use('App\Services\Checkout\PurchaseCheckouts')
@use('App\Support\Admin\IdempotencyKeys')
@php($waiting = $side->state === NonmemberSide::PAYING || $side->state === NonmemberSide::UNKNOWN)
<x-feature::sessions.register.side id="eventNonmemberTitle" part="{{ \App\Http\Controllers\Public\Sessions\NonmemberSide::PART }}" aria-live="polite" :data-mh-read-again="$waiting ? (string) MemberSide::CHECK_AGAIN_SECONDS : null" :data-mh-read-again-for="$waiting ? ($side->purchaseId ?? $session->id) : null" :title="$side->title()" :line="match ($side->state) { NonmemberSide::FORM, NonmemberSide::WAITLIST => NonmemberSide::LINE, NonmemberSide::HELD => $side->heldUntil, default => null }"
                 :price="$side->state === NonmemberSide::HELD ? $side->total : (in_array($side->state, [NonmemberSide::FORM, NonmemberSide::WAITLIST], true) ? $panel->nonmemberPrice : null)" level="2">
    @if ($side->notice !== null && $side->state !== NonmemberSide::WAITLIST)
        <x-alert tone="warning" data-testid="eventNonmemberNotice">{{ $side->notice }}</x-alert>
    @endif
    @if ($side->refusal !== null)
        <div data-testid="eventNonmemberRefused"><x-refusal :refusal="$side->refusal" /></div>
    @endif
    @if ($side->state === NonmemberSide::WAITLIST)
        @if ($side->notice !== null)
            <p data-testid="eventWaitlistPlace">{{ $side->notice }}</p>
        @endif
        @include('public.sessions.visitorWaitlistForm', ['session' => $session, 'key' => $side->key])
    @elseif ($side->state === NonmemberSide::FORM)
        <form method="post" action="{{ route('sessions.purchase', ['sessionId' => $session->id]) }}" id="{{ NonmemberSide::START_FORM }}" data-mh-page data-testid="eventPurchaseForm">
            @csrf
            @if ($side->childRows > 0)
                <button type="submit" class="visually-hidden" tabindex="-1" aria-hidden="true" @if ($side->challenge !== null) disabled data-mh-challenge-send="{{ $side->challenge->challengeId }}" @endif>{{ $side->paid ? NonmemberSide::CONTINUE_PAID : NonmemberSide::CONTINUE_FREE }}</button>
            @endif
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $side->key }}">
            @include('public.sessions.purchaseField', ['field' => 'name', 'name' => 'name', 'label' => 'Your name', 'width' => 'long', 'autocomplete' => 'name'])
            @include('public.sessions.purchaseField', ['field' => 'email', 'name' => 'email', 'label' => 'Email', 'type' => 'email', 'width' => 'long', 'autocomplete' => 'email'])
            @include('public.sessions.purchaseField', ['field' => StartSessionPurchase::CONFIRM_EMAIL_FIELD, 'name' => StartSessionPurchase::CONFIRM_EMAIL_FIELD, 'label' => 'Confirm email', 'type' => 'email', 'width' => 'long', 'autocomplete' => 'email'])
            @if ($side->asksDateOfBirth)
                @include('public.sessions.purchaseField', ['field' => 'dateOfBirth', 'name' => 'dateOfBirth', 'label' => 'Your date of birth', 'type' => 'date', 'width' => 'short', 'autocomplete' => 'bday'])
            @endif
            @if (! ($walkIn ?? false) && ($session->guestLimit ?? 0) > 0)
                @include('public.sessions.guestsField', ['limit' => $session->guestLimit, 'id' => 'eventPurchaseGuestCount'])
            @endif
            @if ($side->takesChildren)
                <input type="hidden" name="{{ StartSessionPurchase::ROWS_FIELD }}" value="{{ $side->childRows }}">
            @endif
            @if ($side->takesChildren && $side->childRows > 0)
                <fieldset class="mb-3" data-testid="eventChildren">
                    <legend class="form-label">Children attending</legend>
                    <div class="mb-3" data-testid="eventAttendsToo">
                        <x-field :field="StartSessionPurchase::ATTENDS_FIELD" id="eventPurchase-attends" :label="NonmemberSide::ATTENDS_TOO" type="checkbox" :checked="$side->attends" />
                    </div>
                    @unless ($side->asksDateOfBirth)
                        @include('public.sessions.purchaseField', ['field' => 'dateOfBirth', 'name' => 'dateOfBirth', 'label' => 'Your date of birth', 'type' => 'date', 'width' => 'short', 'autocomplete' => 'bday'])
                    @endunless
                    <x-repeater name="children" thing="child" :rows="array_fill_keys(array_map(intval(...), array_keys(is_array(old('children')) ? old('children') : [])), [])" :blank="[]" row="public.sessions.childRow" :with="['faults' => $faults, 'session' => $session]" />
                </fieldset>
            @endif
            @include('public.sessions.levelChoice', ['session' => $session, 'people' => [[\App\Support\Sessions\PricingLevelChoices::SELF, 'you']], 'idPrefix' => 'eventPurchaseLevel'])
            <x-feature::billing.pay-with :choice="$side->payChoice" />
            @if ($side->challenge !== null)
                <x-feature::signIn.challenge :challenge="$side->challenge" />
            @endif
            <x-button variant="primary" testid="eventPurchaseButton" class="w-100" :disabled="$side->challenge !== null" :data-mh-challenge-send="$side->challenge?->challengeId">{{ $side->paid ? NonmemberSide::CONTINUE_PAID : NonmemberSide::CONTINUE_FREE }}</x-button>
            <p class="mh-register__after" data-testid="eventPurchaseAfter">{{ $side->paid ? NonmemberSide::AFTER_PAID : NonmemberSide::AFTER_FREE }}</p>
            @if ($side->takesChildren && $side->childRows === 0)
                <p class="mh-register__after" data-testid="eventChildLine">
                    {{ NonmemberSide::CHILD_LINE }}
                    <x-button variant="link" :name="StartSessionPurchase::MORE_FIELD" value="1" testid="eventAddChild" class="p-0 align-baseline" shows-only>{{ NonmemberSide::ADD_CHILD }}</x-button>
                </p>
            @endif
        </form>
        @if ($side->joinKey !== null)
            <div class="mt-3" data-testid="eventVisitorLevelWaitlist">
                <p class="mh-register__after">{{ NonmemberSide::SOLD_OUT_LINE }}</p>
                @include('public.sessions.visitorWaitlistForm', ['session' => $session, 'key' => $side->joinKey])
            </div>
        @endif
    @elseif ($side->state === NonmemberSide::HELD)
        @if ($side->addressWords() !== null)
            <div class="mb-3" data-testid="eventPurchaseAddress">
                <p class="mb-2" data-testid="eventPurchaseAddressShown">{{ $side->addressWords() }}</p>
                <form method="post" action="{{ route('sessions.purchaseAddress', ['sessionId' => $session->id, 'purchaseId' => $side->purchaseId]) }}" data-mh-page data-testid="eventPurchaseChangeAddressForm">
                    @csrf
                    <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), NonmemberSide::HELD_FORM, $side->etag)" />
                    <x-button variant="soft" small testid="eventPurchaseChangeAddress">Edit</x-button>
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
                                <x-status tone="success" data-testid="eventPurchaseAgreementSigned">Signed</x-status>
                            @else
                                <span>{{ $agreement['label'] }}</span>
                                <x-button variant="soft" small :href="$agreement['href']" modal data-mh-page>Sign it now</x-button>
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
                <x-feature::billing.discount-code :action="$side->code->action" :applied="$side->code->applied" :target="\App\Http\Controllers\Public\Sessions\NonmemberSide::PART"
                                 :key="$side->code->key" :refusal="$side->code->refusal"
                                 :etag="\App\Support\Admin\RecordTags::forForm(request(), NonmemberSide::CODE_FORM, $side->etag)" />
                @if ($side->donation !== null)
                    <x-feature::billing.donation-line :line="$side->donation" :target="\App\Http\Controllers\Public\Sessions\NonmemberSide::PART"
                                     :etag="\App\Support\Admin\RecordTags::forForm(request(), NonmemberSide::DONATION_FORM, $side->etag)" />
                @endif
            </div>
        @endif
        @if (! $side->mustSign())
            @if ($side->paid)
                <form method="post" action="{{ route('sessions.purchaseCheckout', ['sessionId' => $session->id, 'purchaseId' => $side->purchaseId]) }}" data-mh-page data-testid="eventPurchasePay">
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $side->key }}">
                    <input type="hidden" name="{{ PurchaseCheckouts::SHOWN }}" value="{{ $side->shown }}">
                    <x-feature::billing.pay-with :choice="$side->payChoice" />
                    @if ($side->challenge !== null)
                        <x-feature::signIn.challenge :challenge="$side->challenge" />
                    @endif
                    <x-button variant="primary" testid="eventPurchasePayButton" class="w-100" :disabled="$side->challenge !== null" :data-mh-challenge-send="$side->challenge?->challengeId">Pay {{ $side->total }}</x-button>
                </form>
            @else
                <form method="post" action="{{ route('sessions.purchaseCompletion', ['sessionId' => $session->id, 'purchaseId' => $side->purchaseId]) }}" data-mh-page data-testid="eventPurchaseFinish">
                    @csrf
                    <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), NonmemberSide::HELD_FORM, $side->etag)" />
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $side->key }}">
                    <x-button variant="primary" testid="eventPurchaseFinishButton" class="w-100">{{ NonmemberSide::FINISH }}</x-button>
                </form>
            @endif
        @endif
        <form method="post" action="{{ route('sessions.purchaseCancellation', ['sessionId' => $session->id, 'purchaseId' => $side->purchaseId]) }}" class="mt-2" data-mh-page data-testid="eventPurchaseLetGo">
            @csrf
            <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), NonmemberSide::HELD_FORM, $side->etag)" />
            <x-button variant="link" testid="eventPurchaseLetGoButton" class="w-100">{{ NonmemberSide::LET_GO_BUTTON }}</x-button>
        </form>
    @elseif ($side->state === NonmemberSide::PAYING || $side->state === NonmemberSide::UNKNOWN)
        <div data-testid="eventNonmemberWaiting" role="status">
            @if ($side->state === NonmemberSide::PAYING)
                <p>{{ MemberSide::PAYING_WORDS }}</p>
            @endif
            <x-button variant="soft" :href="app(\App\Support\Addresses\Addresses::class)->session($session, false)" testid="eventNonmemberCheckAgain" class="w-100">Check again</x-button>
        </div>
    @elseif ($side->state === NonmemberSide::DONE)
        <p data-testid="eventNonmemberEmail">{{ $side->doneWords() }}</p>
        <form method="post" action="{{ route('sessions.purchaseDone', ['sessionId' => $session->id, 'purchaseId' => $side->purchaseId]) }}" data-mh-page data-testid="eventNonmemberAgainForm">
            @csrf
            <x-button variant="soft" testid="eventNonmemberAgain" class="w-100">{{ NonmemberSide::AGAIN_BUTTON }}</x-button>
        </form>
    @else
        <p data-testid="eventNonmemberUnfulfilled">{{ $side->reason ?? NonmemberSide::UNFULFILLED_WORDS }}</p>
        @if ($side->refund !== null)
            <p data-testid="eventNonmemberRefund">{{ $side->refund }}</p>
        @endif
        <form method="post" action="{{ route('sessions.purchaseDone', ['sessionId' => $session->id, 'purchaseId' => $side->purchaseId]) }}" data-mh-page data-testid="eventNonmemberDoneForm">
            @csrf
            <x-button variant="soft" testid="eventNonmemberDoneButton" class="w-100">{{ NonmemberSide::DONE_BUTTON }}</x-button>
        </form>
    @endif
</x-feature::sessions.register.side>
