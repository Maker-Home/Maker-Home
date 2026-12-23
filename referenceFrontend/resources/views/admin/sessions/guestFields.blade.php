{{--
    The guests each person may bring and when a seat frees, of a session's section Registration and prices, the
    latter behind the switch Use the organization's settings (EVT-1, EVT-31). $form is the form's name, $faults
    the page's faults, $values each field's value as the record holds it, $now the value a field stands at,
    $fault a field's fault, and $fromLabel, where not null, that the session starts from another, whose form
    draws no switch and whose choice left empty is that session's. The switch is on where the session follows
    the organization's way, as a new session's, and as sent where the form is drawn again; on, the choices show
    the organization's way disabled, and off, the choice is the session's own. Guests are always the session's
    own.
--}}
@use('App\Http\Controllers\Admin\Sessions\SessionInput')
@use('App\Support\Admin\Sessions\SessionWords')
@inject('waitlistOrganization', 'App\Services\Admin\OrganizationTime')
@php
    $waitlistSwitched = ($fromLabel ?? null) === null;
    $waitlistFollows = $waitlistSwitched && $now(SessionInput::WAITLIST_FOLLOWS) !== '0';
    $organizationMode = $waitlistOrganization->organization()?->waitlistMode;
    $organizationMode = $organizationMode instanceof \BackedEnum ? (string) $organizationMode->value : $organizationMode;
    $waitlistChosen = $waitlistFollows ? ($organizationMode ?? $now('waitlistMode')) : $now('waitlistMode');
@endphp
<x-field :form="$form" :faults="$faults" field="guestLimit" label="Guests each person may bring" type="number" width="short" :value="$values['guestLimit'] ?? ''" hint="From 0 to 8. Each guest takes a seat and is not named. Only a session that is free, requires no agreements and is open to every age alone takes guests." />
<div class="mb-3" data-testid="waitlistModeChoices">
    @if ($waitlistSwitched)
        <div class="form-hint mb-2" data-testid="waitlistLine">Set on the Session settings page; switch it off to set this session's own. Guests are always this session's own.</div>
        <input type="hidden" name="{{ SessionInput::WAITLIST_FOLLOWS }}" value="0">
        <x-field :form="$form" :faults="$faults" :field="SessionInput::WAITLIST_FOLLOWS" label="Use the organization's settings" type="switch" value="1" :checked="$waitlistFollows" testid="waitlistFollows" />
    @endif
    <x-fits as="fieldset" :enabled-when="$waitlistSwitched ? SessionInput::WAITLIST_FOLLOWS.':' : null" :current="$waitlistFollows ? '1' : ''" data-testid="waitlistFollowed">
        <x-choices name="waitlistMode" id="{{ $form }}-waitlistMode" label="When a seat frees" :value="$waitlistChosen" :choices="SessionWords::WAITLIST_MODES" />
    </x-fits>
    @if ($fault('waitlistMode') !== null)
        <div class="invalid-feedback d-block">{{ $fault('waitlistMode') }}</div>
    @endif
</div>
