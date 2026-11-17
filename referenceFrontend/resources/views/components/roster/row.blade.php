{{--
    One person on the roster (<x-roster>): the name; under it one line, drawn only where it has something
    to say, with how many guests they bring (`guests`) and "Waiver not signed" where they have not signed
    the waiver the event asks (`waiverSigned`); then the state, "Not checked in" or "Checked in" with the
    time (`checkedInAt`, in the organization's time zone), and "Completed" where the mark is set
    (`completed`); then two buttons, each a form of its own, so the row works with script off.

    The first sends to `checkIn`: "Check in" as a POST, carrying the idempotency key `key` where one is
    given, or, once checked in, "Undo" as a DELETE. The second sends to `completion`: "Mark completed" as a
    PUT or, once completed, "Undo" as a DELETE. Both addresses and every value are the page's: the row
    calls nothing and works nothing out. Each button names the person to a screen reader, and each state
    has its words and its icon, so the colour is never the only sign. `testid` names the row.

        <x-roster.row name="Sample Person" :guests="2" :waiver-signed="false" :checked-in-at="$arrived"
            :completed="false" :check-in="$checkIn" :completion="$completion" :key="$key" />

    Classes: .mh-roster__row, .mh-roster__who, .mh-roster__name, .mh-roster__line, .mh-roster__waiver,
    .mh-roster__state, .mh-roster__mark, .mh-roster__mark--in, .mh-roster__mark--done,
    .mh-roster__actions, .mh-roster__form.
--}}
@props(['name', 'checkIn', 'completion', 'guests' => 0, 'waiverSigned' => true, 'checkedInAt' => null, 'completed' => false, 'key' => null, 'testid' => 'rosterRow'])
@inject('organizationTime', 'App\Services\Admin\OrganizationTime')
@php
    $checkedIn = $checkedInAt instanceof \DateTimeInterface;
    $guestCount = max(0, (int) $guests);
    $arrived = $checkedIn ? \DateTimeImmutable::createFromInterface($checkedInAt) : null;
@endphp
<li {{ $attributes->class(['mh-roster__row']) }} data-testid="{{ $testid }}">
    <div class="mh-roster__who">
        <span class="mh-roster__name" data-testid="{{ $testid }}Name">{{ $name }}</span>
        @if ($guestCount > 0 || ! $waiverSigned)
            <span class="mh-roster__line">
                @if ($guestCount > 0)
                    <span>{{ $guestCount }} {{ $guestCount === 1 ? 'guest' : 'guests' }}</span>
                @endif
                @if (! $waiverSigned)
                    <span class="mh-roster__waiver"><x-icon name="alert-triangle" /> Waiver not signed</span>
                @endif
            </span>
        @endif
    </div>
    <p class="mh-roster__state" data-testid="{{ $testid }}State">
        @if ($arrived !== null)
            <span class="mh-roster__mark mh-roster__mark--in"><x-icon name="circle-check" /> Checked in <time datetime="{{ $arrived->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') }}">{{ $arrived->setTimezone($organizationTime->zone())->format('g:i A') }}</time></span>
        @else
            <span class="mh-roster__mark">Not checked in</span>
        @endif
        @if ($completed)
            <span class="mh-roster__mark mh-roster__mark--done"><x-icon name="circle-check" /> Completed</span>
        @endif
    </p>
    <div class="mh-roster__actions">
        <form method="post" action="{{ $checkIn }}" class="mh-roster__form" data-testid="{{ $testid }}CheckIn">
            @csrf
            @if ($checkedIn)
                @method('DELETE')
                <button type="submit" class="btn btn-outline-secondary w-100">Undo<span class="visually-hidden"> check-in for {{ $name }}</span></button>
            @else
                @if ($key !== null && $key !== '')
                    <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $key }}">
                @endif
                <button type="submit" class="btn btn-primary w-100">Check in<span class="visually-hidden"> {{ $name }}</span></button>
            @endif
        </form>
        <form method="post" action="{{ $completion }}" class="mh-roster__form" data-testid="{{ $testid }}Completion">
            @csrf
            @if ($completed)
                @method('DELETE')
                <button type="submit" class="btn btn-outline-secondary w-100">Undo<span class="visually-hidden"> completed for {{ $name }}</span></button>
            @else
                @method('PUT')
                <button type="submit" class="btn btn-outline-primary w-100">Mark completed<span class="visually-hidden"> for {{ $name }}</span></button>
            @endif
        </form>
    </div>
</li>
