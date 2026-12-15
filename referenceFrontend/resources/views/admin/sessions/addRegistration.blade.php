{{--
    Registering a person for a session (App\Http\Controllers\Admin\Sessions\ShowAddRegistration, ADM-1): the
    reason, where the session offers several the pricing level they register as ($levels, from
    App\Support\Sessions\PricingLevelChoices::options(), one sold out drawn disabled), and whether at no
    charge or with an invoice left for the person to pay. It is a form's own page
    (<x-modal-page>): the people found open it in a modal, and it is a page of its own with script off. A
    refusal comes back here, drawn in the server's words with what was typed. $name is the person's name
    where the admin may read it; $key the form's idempotency key; $required the names of the certifications
    the class requires; $lacking the names of those the person does not hold, said above the button, since
    the admin's registration goes on without them, or null where the admin's view of the person's holdings
    is limited, so that line is not drawn.
--}}
@use('App\Http\Controllers\Admin\Sessions\ShowAddRegistration')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
@endphp
<x-layouts.admin :title="ShowAddRegistration::TITLE" width="reading">
    <x-modal-page operation="registerPersonForSession" :title="ShowAddRegistration::TITLE" id="addRegistration" testid="addRegistrationForm" save="Register them"
                  :back="route('admin.sessions.show', ['sessionId' => $sessionId, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())])"
                  :action="route('admin.sessions.registrations.add', ['sessionId' => $sessionId, 'personId' => $personId, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())])"
                  :refusal="$refused">
        @if ($name !== null)
            <x-slot:line>Register {{ $name }} for this session.</x-slot:line>
        @endif
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
        <x-field field="reason" id="addRegistrationReason" label="Reason" type="textarea" rows="2" maxlength="500" required :value="old('reason', '')" :error="$refused?->fields['reason'] ?? null" hint="It is kept with the registration." />
        @if ($levels !== [])
            <x-choices class="mb-3" data-testid="addRegistrationLevels" name="pricingLevelId" id="addRegistrationLevel" label="Pricing level" stacked :hide-label="false" :value="old('pricingLevelId')"
                       :choices="collect($levels)->mapWithKeys(static fn (array $level): array => [$level['id'] => $level['name'].($level['soldOut'] ? ' (sold out)' : '')])->all()"
                       :disabled-choices="array_column(array_filter($levels, static fn (array $level): bool => $level['soldOut']), 'id')"
                       :hints="array_filter(array_column($levels, 'description', 'id'), static fn (?string $words): bool => $words !== null)"
                       :error="$refused?->fields['pricingLevelId'] ?? null" />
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
