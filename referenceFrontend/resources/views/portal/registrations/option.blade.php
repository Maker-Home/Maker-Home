{{--
    Change option (App\Http\Controllers\Portal\Registrations\ShowChangePricingLevel, EVT-44, W-134): the form
    that changes a registration's option, its pricing level, which a person's registrations, an admin's list of
    who is registered and an instructor's card open in the modal ($place says which). $registration is the
    registration as its read answers it, with each other option it may change to and what a change to it costs
    or gives back now; $session names the options. Each other option is a choice with its name, its line and what
    it costs or gives back (App\Support\Portal\OptionChangeWords::money()), a sold-out one drawn disabled and
    marked sold out. Where an option costs more, $payWith offers how it is paid: a person's saved card or
    another card, or an admin's charge of the payer's saved card, drawn disabled with why where they may not,
    or the code the person scans; and the form carries back what the saved card is charged for each option.
    Change option sends the one chosen with the form's key ($key), the page it was opened
    from and the registration's tag. Where the server says it may not be changed now, $notNow says why, and
    the press is drawn disabled with those words, and no option is offered. A refusal is drawn at the top, in the server's words. It is
    a form's own page (<x-modal-page>), a page of its own with script off.
--}}
@use('App\Http\Controllers\Portal\Registrations\ChangePricingLevel')
@use('App\Http\Controllers\Portal\Registrations\OptionChangePlace')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Portal\OptionChangeWords')
<x-layouts.portal :title="OptionChangeWords::TITLE" width="reading">
    @php
        $why = $notNow ?? (($registration->pricingLevelChanges ?? []) === [] ? OptionChangeWords::NOT_ALLOWED : null);
    @endphp
    <x-modal-page :title="OptionChangeWords::TITLE" id="changeOption" testid="changeOptionForm" :save="OptionChangeWords::LABEL"
                      :back="$back" :action="route('portal.registrations.changeOption', ['registrationId' => $registration->id])" :refusal="$faults->refusalFor(ChangePricingLevel::FORM)"
                      :etag="\App\Support\Admin\RecordTags::forForm(request(), ChangePricingLevel::FORM, $registration->etag)" :save-disabled="$why">
            @if ($why !== null)
                <p data-testid="changeOptionNotNow">{{ $why }}</p>
            @endif
            <p data-testid="changeOptionNow">{{ $session->title }}. Now: {{ $registration->pricingLevel?->name ?? 'Option' }}.</p>
            @php
                $options = [];
                $hints = [];
                foreach ($registration->pricingLevelChanges ?? [] as $option) {
                    $options[$option->pricingLevelId] = OptionChangeWords::name($session, $option->pricingLevelId);
                    $hints[$option->pricingLevelId] = $option->soldOut ? OptionChangeWords::SOLD_OUT : OptionChangeWords::money($option);
                }
                $soldOut = array_values(array_map(static fn (\App\ApiClient\PricingLevelChangeOption $option): string => $option->pricingLevelId, array_filter($registration->pricingLevelChanges ?? [], static fn (\App\ApiClient\PricingLevelChangeOption $option): bool => $option->soldOut)));
            @endphp
            @if ($why === null)
            <x-choices :name="ChangePricingLevel::FIELD" id="changeOptionChoice" label="Change to" :choices="$options" :hints="$hints" :disabled-choices="$soldOut" stacked data-testid="changeOptionChoices" />
            @if ($payWith !== null)
                <x-choices :name="OptionChangeWords::PAY_WITH" id="changeOptionPayWith" label="If it costs more, pay with" :value="$payWith['chosen']" :choices="$payWith['choices']" :hints="$payWith['disabled']" :disabled-choices="array_keys($payWith['disabled'])" stacked data-testid="changeOptionPayWith" />
            @endif
            @foreach ($registration->pricingLevelChanges ?? [] as $option)
                @if ($option->amountDue !== null)
                    <input type="hidden" name="{{ OptionChangeWords::SHOWN }}[{{ $option->pricingLevelId }}]" value="{{ \App\Support\Payments\AmountShown::field($option->amountDue) }}">
                @endif
            @endforeach
            @endif
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
            <input type="hidden" name="{{ OptionChangePlace::FIELD }}" value="{{ $place->value }}">
    </x-modal-page>
</x-layouts.portal>
