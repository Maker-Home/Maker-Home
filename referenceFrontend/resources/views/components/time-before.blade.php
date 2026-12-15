{{--
    The kit's field of a time with a unit (App\Support\Kit\TimeBefore, docs/design.md EVT-7, ADM-21): an
    amount and, beside it as its suffix, a unit. It is sent as `<field>[amount]` and `<field>[unit]`. A time
    before a start is hours or days, and the form's input reads it into whole hours: `hours` is what the record
    holds, drawn in days where it is a whole number of days of one or more, else in hours, and empty where it
    is null. A time the server keeps in seconds, `inSeconds`, is minutes, hours or days, and the form's input
    reads it into seconds (TimeBefore::seconds()): `seconds` is what the record holds, drawn in the largest
    unit that holds it whole, and empty where it is null. A form drawn again
    after a refusal shows what was typed. `field` is the field as the operation names it, which a refusal
    marks; `form`, `faults`, `label`, `hint`, `noPermission`, `disabled`, `hideLabel` and `testid` are
    <x-field>'s. The unit is named to a screen reader with the label's words. `placeholder` is the amount's
    grey words where no hours are given.
    `after` is a word drawn after the unit, as "before". `group`, where given, is the group of the form it
    stands in, sent as `<group>[<field>][amount]`, as the session's own terms stand apart from a new
    program's on New session; a refusal still marks it by `field`.

        <x-time-before :form="$form" :faults="$faults" field="cancelHoursBefore" label="Cancel for a full refund until" :hours="48" />
        <x-time-before :form="$form" :faults="$faults" field="sessionSeatHoldSeconds" label="How long a seat is held" :seconds="600" in-seconds />
--}}
@props(['form' => null, 'field', 'label', 'hours' => null, 'seconds' => null, 'inSeconds' => false, 'hint' => null, 'faults' => null, 'noPermission' => false, 'disabled' => false, 'testid' => null, 'hideLabel' => false, 'placeholder' => null, 'after' => null, 'group' => null])
@php
    $faults ??= \App\Support\Admin\FormFaults::fromSession(app(\Illuminate\Contracts\Session\Session::class));
    $drawn = $inSeconds ? \App\Support\Kit\TimeBefore::drawnSeconds($seconds) : \App\Support\Kit\TimeBefore::drawn($hours);
    $redrawn = $form !== null && $faults->form === $form;
    $dotted = ($group !== null ? $group.'.' : '').$field;
    $sentAs = $group !== null ? $group.'['.$field.']' : $field;
    $typedUnit = $redrawn ? old($dotted.'.'.\App\Support\Kit\TimeBefore::UNIT) : null;
    $offered = $inSeconds ? \App\Support\Kit\TimeBefore::secondUnits(is_string($typedUnit) ? $typedUnit : $drawn[\App\Support\Kit\TimeBefore::UNIT]) : \App\Support\Kit\TimeBefore::UNITS;
    $unit = is_string($typedUnit) && isset($offered[$typedUnit]) ? $typedUnit : $drawn[\App\Support\Kit\TimeBefore::UNIT];
    $baseId = ($form !== null ? $form.'-' : '').($group !== null ? $group.'-' : '').$field;
@endphp
<x-field :form="$form" :faults="$faults" :field="$dotted.'.'.\App\Support\Kit\TimeBefore::AMOUNT" :name="$sentAs.'['.\App\Support\Kit\TimeBefore::AMOUNT.']'" :id="$baseId" :api-field="$field"
         :label="$label" type="number" width="medium" min="0" inputmode="numeric" :value="$drawn[\App\Support\Kit\TimeBefore::AMOUNT]" :hint="$hint"
         :no-permission="$noPermission" :disabled="$disabled" :testid="$testid" :hide-label="$hideLabel" :placeholder="$placeholder">
    <x-slot:suffix>
        <select class="form-select mh-time-before__unit" name="{{ $sentAs }}[{{ \App\Support\Kit\TimeBefore::UNIT }}]" id="{{ $baseId }}-unit" aria-label="{{ $label }}: unit"@if ($testid !== null) data-testid="{{ $testid }}-unit"@endif @disabled($noPermission || $disabled)>
            @foreach ($offered as $unitValue => $unitWords)
                <option value="{{ $unitValue }}" @selected($unitValue === $unit)>{{ $unitWords }}</option>
            @endforeach
        </select>
        @if ($after !== null)
            <span class="input-group-text">{{ $after }}</span>
        @endif
    </x-slot:suffix>
</x-field>
