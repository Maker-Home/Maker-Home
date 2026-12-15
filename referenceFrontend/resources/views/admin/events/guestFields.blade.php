{{--
    The guests each person may bring and when a seat frees, of an event's section Registration and prices
    (admin.events.registrationAndPrices, docs/design.md EVT-1, EVT-31). $form is the form's name, $faults the
    page's faults, $values each field's value as the record holds it, $now the value a field stands at and
    $fault a field's fault (App\Support\Admin\Events\EventDetailsDrawn), $ownPrices whether the form is a
    general event's, and $fromLabel, where not null, that the event starts from another.

    When a seat frees stands behind the switch Use the organization's settings
    (App\Http\Controllers\Admin\Events\EventInput::WAITLIST_FOLLOWS), after a hidden `0`: on where the event's
    read says it follows the organization's way (`waitlistModeOwn` false), as a new event's, and as it was sent
    where the form is drawn again. On, the choices are drawn disabled showing the organization's way, as its
    read gives it, and the kit's rule (<x-fits> enabledWhen) enables them while the switch is turned off,
    keeping that way as a start. Off, the choice is the event's own. Guests are always the event's own. The
    form of an event started from another draws no switch, and a choice left empty there is that event's.
--}}
@use('App\Http\Controllers\Admin\Events\EventInput')
@use('App\Support\Admin\Events\EventWords')
@inject('waitlistOrganization', 'App\Services\Admin\OrganizationTime')
@php
    $waitlistSwitched = ($fromLabel ?? null) === null;
    $waitlistFollows = $waitlistSwitched && $now(EventInput::WAITLIST_FOLLOWS) !== '0';
    $organizationMode = $waitlistOrganization->organization()?->waitlistMode;
    $organizationMode = $organizationMode instanceof \BackedEnum ? (string) $organizationMode->value : $organizationMode;
    $waitlistWord = ($ownPrices ?? true) ? 'event' : 'class';
    $waitlistChosen = $waitlistFollows ? ($organizationMode ?? $now('waitlistMode')) : $now('waitlistMode');
@endphp
<x-field :form="$form" :faults="$faults" field="guestLimit" label="Guests each person may bring" type="number" width="short" :value="$values['guestLimit'] ?? ''" hint="From 0 to 8. Each guest takes a seat and is not named. Only an event that is free, requires no agreements and is open to every age alone takes guests." />
<div class="mb-3" data-testid="waitlistModeChoices">
    @if ($waitlistSwitched)
        <div class="form-hint mb-2" data-testid="waitlistLine">Set on the Event settings page; switch it off to set this {{ $waitlistWord }}'s own. Guests are always this {{ $waitlistWord }}'s own.</div>
        <input type="hidden" name="{{ EventInput::WAITLIST_FOLLOWS }}" value="0">
        <x-field :form="$form" :faults="$faults" :field="EventInput::WAITLIST_FOLLOWS" label="Use the organization's settings" type="switch" value="1" :checked="$waitlistFollows" testid="waitlistFollows" />
    @endif
    <x-fits as="fieldset" :enabled-when="$waitlistSwitched ? EventInput::WAITLIST_FOLLOWS.':' : null" :current="$waitlistFollows ? '1' : ''" data-testid="waitlistFollowed">
        <x-choices name="waitlistMode" id="{{ $form }}-waitlistMode" label="When a seat frees" :value="$waitlistChosen" :choices="EventWords::WAITLIST_MODES" />
    </x-fits>
    @if ($fault('waitlistMode') !== null)
        <div class="invalid-feedback d-block">{{ $fault('waitlistMode') }}</div>
    @endif
</div>
