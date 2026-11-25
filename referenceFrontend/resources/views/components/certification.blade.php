{{--
    One certification and where a person stands with it, as a card in the event card's layout. On the
    left: its name (`name`); a line with its days by its state (`state`, App\Enums\CertificationState):
    "Valid until" and the day (`validUntil`, the day as the API writes it), or "Does not expire" where it
    has none, while it is current or due for renewal; "Expired" and the day, then "Renew by" and the last
    day it can be renewed (`renewableUntil`), once expired; "Expired" and the day once lapsed; "Revoked"
    and the moment (`revokedAt`) with the reason under it (`reason`). Then how the last grant was made
    (`grantMethod`, App\Enums\CertificationGrantMethod) and its day (`grantedOn`), where the page gives
    them, and under it what a grant by hand was made without (`grantedWithout`, "Granted without: …"), where
    the page gives it, and the grant's note (`note`, "Note: …"), where it has one. Then, for any state but current, the course that would get the person there (`course`) with its
    next class (`nextClass`, a moment), or that none is scheduled. On the right, past a rule: the state's
    word with its dot, and one small button, "Details", to the next class's page in the modal (`href`),
    drawn only where there is one, then the page's own buttons (slot `actions`). The class is another
    record, so its link is marked a page of its own (data-mh-page) and names no part of the page under the
    modal. The card calls nothing
    and works nothing out: every value is the page's, from what the server answered. `testid` names it.

        <x-certification name="Laser cutter" :state="$state" valid-until="2030-01-31"
            course="Laser cutter refresher" :next-class="$startsAt" :href="$eventPage" />

    Classes: .mh-cert, .mh-cert__body, .mh-cert__title, .mh-cert__meta, .mh-cert__reason,
    .mh-cert__class, .mh-cert__side, .mh-cert__state, .mh-cert__state--due, .mh-cert__state--stopped,
    .mh-cert__state--none.
--}}
@props(['name', 'state', 'validUntil' => null, 'renewableUntil' => null, 'revokedAt' => null, 'reason' => null, 'grantMethod' => null, 'grantedOn' => null, 'grantedWithout' => null, 'note' => null, 'course' => null, 'nextClass' => null, 'href' => null, 'testid' => 'certification'])
@php
    $state = $state instanceof \App\Enums\CertificationState ? $state : \App\Enums\CertificationState::from((string) $state);
    $given = static fn (mixed $value): bool => is_string($value) && $value !== '';
    $method = $grantMethod instanceof \App\Enums\CertificationGrantMethod ? $grantMethod : \App\Enums\CertificationGrantMethod::tryFrom((string) $grantMethod);
@endphp
<article {{ $attributes->class(['mh-cert']) }} aria-labelledby="{{ $testid }}Name" data-testid="{{ $testid }}">
    <div class="mh-cert__body">
        <p class="mh-cert__title" id="{{ $testid }}Name">{{ $name }}</p>
        @if ($state === \App\Enums\CertificationState::Current || $state === \App\Enums\CertificationState::DueForRenewal)
            <p class="mh-cert__meta" data-testid="{{ $testid }}Days">@if ($given($validUntil))Valid until <x-certification.day :on="$validUntil" />@else Does not expire @endif</p>
        @elseif ($state === \App\Enums\CertificationState::Expired && ($given($validUntil) || $given($renewableUntil)))
            <p class="mh-cert__meta" data-testid="{{ $testid }}Days">
                @if ($given($validUntil))
                    <span>Expired <x-certification.day :on="$validUntil" /></span>
                @endif
                @if ($given($renewableUntil))
                    <span>Renew by <x-certification.day :on="$renewableUntil" /></span>
                @endif
            </p>
        @elseif ($state === \App\Enums\CertificationState::Lapsed && $given($validUntil))
            <p class="mh-cert__meta" data-testid="{{ $testid }}Days">Expired <x-certification.day :on="$validUntil" /></p>
        @elseif ($state === \App\Enums\CertificationState::Revoked)
            @if ($revokedAt instanceof \DateTimeInterface)
                <p class="mh-cert__meta" data-testid="{{ $testid }}Days">Revoked <x-moment :at="$revokedAt" /></p>
            @endif
            @if ($given($reason))
                <p class="mh-cert__reason" data-testid="{{ $testid }}Reason">Reason: {{ $reason }}</p>
            @endif
        @endif
        @if ($state !== \App\Enums\CertificationState::NotHeld && $method !== null)
            <p class="mh-cert__meta" data-testid="{{ $testid }}Granted">{{ $method->words() }}@if ($given($grantedOn)), <x-certification.day :on="$grantedOn" />@endif</p>
        @endif
        @if ($state !== \App\Enums\CertificationState::NotHeld && $given($grantedWithout))
            <p class="mh-cert__meta" data-testid="{{ $testid }}GrantedWithout">{{ $grantedWithout }}</p>
        @endif
        @if ($state !== \App\Enums\CertificationState::NotHeld && $given($note))
            <p class="mh-cert__meta" data-testid="{{ $testid }}Note">Note: {{ $note }}</p>
        @endif
        @if ($state !== \App\Enums\CertificationState::Current && $given($course))
            <p class="mh-cert__class" data-testid="{{ $testid }}Class">@if ($nextClass instanceof \DateTimeInterface)Next class: {{ $course }}, <x-moment :at="$nextClass" />@else{{ $course }}: no class scheduled @endif</p>
        @endif
    </div>
    <div class="mh-cert__side">
        <p class="{{ $state->classes() }}" data-testid="{{ $testid }}State">{{ $state->word() }}</p>
        @if ($given($href))
            <a class="btn btn-sm btn-outline-secondary" href="{{ $href }}" data-mh-modal data-mh-page data-testid="{{ $testid }}Details">Details<span class="visually-hidden"> of the next class for {{ $name }}</span></a>
        @endif
        {{ $actions ?? '' }}
    </div>
</article>
