{{--
    Registering a person for an event (App\Http\Controllers\Admin\Events\ShowAddRegistration, ADM-1): the
    reason, where the event offers several the pricing level they register as ($levels, from
    App\Support\Events\PricingLevelChoices::options(), one sold out drawn disabled), and whether at no
    charge or with an invoice left for the person to pay. It is a form's own page
    (<x-modal-page>): the people found open it in a modal, and it is a page of its own with script off. A
    refusal comes back here, drawn in the server's words with what was typed. $name is the person's name
    where the admin may read it; $key the form's idempotency key; $required the names of the certifications
    the class requires; $lacking the names of those the person does not hold, said above the button, since
    the admin's registration goes on without them, or null where the admin's view of the person's holdings
    is limited, so that line is not drawn.
--}}
@use('App\Http\Controllers\Admin\Events\ShowAddRegistration')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
@endphp
<x-layouts.admin :title="ShowAddRegistration::TITLE" width="reading">
    <x-modal-page :title="ShowAddRegistration::TITLE" id="addRegistration" testid="addRegistrationForm" save="Register them"
                  :back="route('admin.events.show', ['eventId' => $eventId])"
                  :action="route('admin.events.registrations.add', ['eventId' => $eventId, 'personId' => $personId])"
                  :refusal="$refused">
        @if ($name !== null)
            <x-slot:line>Register {{ $name }} for this event.</x-slot:line>
        @endif
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
        <div class="mb-3">
            <label class="form-label required" for="addRegistrationReason">Reason</label>
            <textarea @class(['form-control', 'is-invalid' => $refused?->concerns('reason')]) id="addRegistrationReason" name="reason" rows="2" maxlength="500" required aria-describedby="addRegistrationReasonHint addRegistrationReasonError">{{ old('reason', '') }}</textarea>
            <div class="form-hint" id="addRegistrationReasonHint">It is kept with the registration.</div>
            <x-admin.field-error field="reason" id="addRegistrationReasonError" />
        </div>
        @if ($levels !== [])
            <fieldset class="mb-3" data-testid="addRegistrationLevels">
                <legend class="form-label">Pricing level</legend>
                @foreach ($levels as $levelIndex => $levelOption)
                    <label @class(['form-check', 'text-secondary' => $levelOption['soldOut']]) data-testid="addRegistrationLevel">
                        <input class="form-check-input" type="radio" name="pricingLevelId" value="{{ $levelOption['id'] }}" @checked(old('pricingLevelId') === $levelOption['id']) @disabled($levelOption['soldOut'])>
                        <span class="form-check-label">{{ $levelOption['name'] }}{{ $levelOption['soldOut'] ? ' (sold out)' : '' }}</span>
                        @if ($levelOption['description'] !== null)
                            <small class="form-hint d-block">{{ $levelOption['description'] }}</small>
                        @endif
                    </label>
                @endforeach
                <x-admin.field-error field="pricingLevelId" id="addRegistrationLevelError" />
            </fieldset>
        @endif
        <x-choices name="charge" id="addRegistrationCharge" label="What they pay" stacked
                   :choices="['none' => 'Nothing: they attend at no charge', 'invoice' => 'Their price: an invoice is left for them to pay']" :value="old('charge', 'none')" />
        <p class="form-hint mb-0">Nobody's saved card is charged. Every check of registering runs.</p>
        @if ($required !== [])
            <p class="form-hint mt-2 mb-0" data-testid="addRegistrationRequired">Requires: {{ implode(', ', $required) }}.</p>
        @endif
        @if ($lacking !== null && $lacking !== [])
            <p class="text-warning mt-2 mb-0" data-testid="addRegistrationLacking">Does not hold: {{ implode(', ', $lacking) }}.</p>
        @endif
    </x-modal-page>
</x-layouts.admin>
