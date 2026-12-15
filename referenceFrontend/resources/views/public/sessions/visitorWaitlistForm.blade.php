{{--
    The form by which a visitor joins a session's waiting list (docs/design.md EVT-6, EVT-31), on the
    nonmember's side (public/sessions/nonmemberSide.blade.php): the email address typed twice, "Email" and
    "Confirm email", which the place's messages go to; at a session that waits by pricing level, the
    sold-out level whose list is joined (App\Support\Sessions\PricingLevelChoices::waitable); and "Join the
    waiting list". Nothing is paid to join. $session is readSession's answer and $key the press's idempotency
    key. Its fields are marked where the server's refusal of it names them (NonmemberSide::WAITLIST_FORM).
    It acts in place, redrawing the side (ShowSession::NONMEMBER_WAITLIST).
--}}
@use('App\Http\Controllers\Public\Sessions\NonmemberSide')
@use('App\Http\Controllers\Public\Sessions\StartSessionPurchase')
@use('App\Http\Controllers\Public\Sessions\WaitlistWords')
@use('App\Support\Admin\IdempotencyKeys')
<form method="post" action="{{ route('sessions.joinWaitlist', ['sessionId' => $session->id]) }}" data-mh-target="{{ \App\Http\Controllers\Public\Sessions\ShowSession::NONMEMBER_WAITLIST }}" data-testid="eventJoinWaitlist">
    @csrf
    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
    @include('public.sessions.purchaseField', ['form' => NonmemberSide::WAITLIST_FORM, 'field' => 'email', 'name' => 'email', 'label' => 'Email', 'type' => 'email', 'width' => 'long', 'autocomplete' => 'email'])
    @include('public.sessions.purchaseField', ['form' => NonmemberSide::WAITLIST_FORM, 'field' => StartSessionPurchase::CONFIRM_EMAIL_FIELD, 'name' => StartSessionPurchase::CONFIRM_EMAIL_FIELD, 'label' => 'Confirm email', 'type' => 'email', 'width' => 'long', 'autocomplete' => 'email'])
    @php($waitLevels = \App\Support\Sessions\PricingLevelChoices::waitable($session))
    @if ($waitLevels !== [])
        <x-choices class="mb-3" data-testid="eventWaitlistLevel" :name="WaitlistWords::LEVEL_FIELD" id="eventWaitlistLevel" label="Option"
                   :choices="array_column(array_map(static fn ($level): array => [$level->id, (string) $level->name], $waitLevels), 1, 0)"
                   :value="old(WaitlistWords::LEVEL_FIELD, $waitLevels[0]->id)" />
    @endif
    <x-button variant="primary" class="w-100">{{ WaitlistWords::JOIN }}</x-button>
</form>
