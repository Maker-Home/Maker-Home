{{--
    The form by which a visitor joins an event's waiting list (docs/design.md EVT-6, EVT-31), on the
    nonmember's side (public/events/nonmemberSide.blade.php): the email address typed twice, "Email" and
    "Confirm email", which the place's messages go to; at an event that waits by pricing level, the
    sold-out level whose list is joined (App\Support\Events\PricingLevelChoices::waitable); and "Join the
    waiting list". Nothing is paid to join. $event is readEvent's answer and $key the press's idempotency
    key. Its fields are marked where the server's refusal of it names them (NonmemberSide::WAITLIST_FORM).
    It acts in place, redrawing the side (ShowEvent::NONMEMBER_WAITLIST).
--}}
@use('App\Http\Controllers\Public\Events\NonmemberSide')
@use('App\Http\Controllers\Public\Events\StartEventPurchase')
@use('App\Http\Controllers\Public\Events\WaitlistWords')
@use('App\Support\Admin\IdempotencyKeys')
<form method="post" action="{{ route('events.joinWaitlist', ['eventId' => $event->id]) }}" data-mh-target="{{ \App\Http\Controllers\Public\Events\ShowEvent::NONMEMBER_WAITLIST }}" data-testid="eventJoinWaitlist">
    @csrf
    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
    @include('public.events.purchaseField', ['form' => NonmemberSide::WAITLIST_FORM, 'field' => 'email', 'name' => 'email', 'label' => 'Email', 'type' => 'email', 'width' => 'long', 'autocomplete' => 'email'])
    @include('public.events.purchaseField', ['form' => NonmemberSide::WAITLIST_FORM, 'field' => StartEventPurchase::CONFIRM_EMAIL_FIELD, 'name' => StartEventPurchase::CONFIRM_EMAIL_FIELD, 'label' => 'Confirm email', 'type' => 'email', 'width' => 'long', 'autocomplete' => 'email'])
    @php($waitLevels = \App\Support\Events\PricingLevelChoices::waitable($event))
    @if ($waitLevels !== [])
        <x-choices class="mb-3" data-testid="eventWaitlistLevel" :name="WaitlistWords::LEVEL_FIELD" id="eventWaitlistLevel" label="Option"
                   :choices="array_column(array_map(static fn ($level): array => [$level->id, (string) $level->name], $waitLevels), 1, 0)"
                   :value="old(WaitlistWords::LEVEL_FIELD, $waitLevels[0]->id)" />
    @endif
    <x-button variant="primary" class="w-100">{{ WaitlistWords::JOIN }}</x-button>
</form>
