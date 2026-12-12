{{--
    The guests each person may bring and when a seat frees, of an event's section Registration and prices
    (admin.events.registrationAndPrices, docs/design.md EVT-1). $form is the form's name, $faults the page's
    faults, $values each field's value as the record holds it, $now the value a field stands at and $fault a
    field's fault (App\Support\Admin\Events\EventDetailsDrawn).
--}}
@use('App\Support\Admin\Events\EventWords')
<x-field :form="$form" :faults="$faults" field="guestLimit" label="Guests each person may bring" type="number" width="short" :value="$values['guestLimit'] ?? ''" hint="From 0 to 8. Each guest takes a seat and is not named. Only an event that is free, requires no agreements and is open to every age alone takes guests." />
<div class="mb-3" data-testid="waitlistModeChoices">
    <x-choices name="waitlistMode" id="{{ $form }}-waitlistMode" label="When a seat frees" :value="$now('waitlistMode')" :choices="EventWords::WAITLIST_MODES" />
    @if ($fault('waitlistMode') !== null)
        <div class="invalid-feedback d-block">{{ $fault('waitlistMode') }}</div>
    @endif
</div>
