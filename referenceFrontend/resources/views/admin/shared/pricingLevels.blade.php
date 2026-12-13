{{--
    The pricing levels of a course or a general event, on the forms that make and change them (docs/design.md
    EVT-43, App\Support\Admin\Events\PricingLevelForm): one row for each level it offers, none for a new
    record, each a name, a line of description, a member's price, a nonmember's price, a materials fee and
    the most registrations of it at one event, with Remove, and "+ Add pricing level" under them (<x-repeater>,
    admin.shared.pricingLevelRow), eight at most. The levels are a table, one row each under the columns' head,
    and on a phone each stands as a small card; the hint under the legend says once what the fields take. A level's name is asked only where there are several: with
    one, it may be left empty and no page names it. Each price is typed in $currency, the organization's
    currency (empty where it could not be read, and then no price can be typed); empty is not set, never
    zero. $form is the form's name; $levels the record's levels as the API answered them, or null for a new
    one; $drawnField, where given, the name of the hidden field that carries what the form drew, so a change
    sends the levels only where they were typed otherwise. The fieldset carries the hidden
    PricingLevelForm::DRAWN, so a list left with no rows is sent empty and refused, and a fieldset drawn
    disabled sends nothing. After a refusal, or a press of Add or Remove with
    script off, the rows are drawn as they were typed. A refusal of the whole list is drawn above the rows,
    and one of a row's field beside that field. $rowTaxChoices, given on the forms that make a course or a
    general event (App\Http\Controllers\Admin\Events\EventTaxClasses::choices()), draws each row's own tax
    class of the seat and of the materials fee, since a level has no id until it is made
    (App\Support\Admin\Events\LevelTaxClasses); null draws none.

    $seatLimit, where given, draws above the levels how seats are limited, one way or the other and never
    both (docs/design.md EVT-43): a select Seat limit, No limit ($seatLimit['none'], the words of the first
    choice), one number for the whole record ($seatLimit['whole']) or a number for each level, and under it
    Seats, the record's number ($seatLimit['seats'], with $seatLimit['hint'] under it), shown only for the
    second, while the rows' Seats column shows only for the third (<x-fits>). The choice starts as the
    record stands (PricingLevelForm::seatLimitOf()), or as typed after a refusal. A number for each level
    is not offered while there is one level, unless the level already has one; the script offers it as a
    second row is added. The select's hint says the rule, and only the one chosen is sent
    (PricingLevelForm::keptSeatLimit()).
--}}
@use('App\Support\Admin\Events\PricingLevelForm')
@php
    $levelsTyped = $faults->form === $form && is_array(old(PricingLevelForm::FIELD));
    $levelRows = $levelsTyped ? PricingLevelForm::rowsTyped(old(PricingLevelForm::FIELD)) : PricingLevelForm::rowsOf($levels);
    $levelsFault = $faults->fieldFor($form, PricingLevelForm::FIELD);
    $seatLimit ??= null;
    $seatsWhen = PricingLevelForm::SEAT_LIMIT.':'.PricingLevelForm::EACH;
    if ($seatLimit !== null) {
        $seatTyped = $faults->form === $form ? old(PricingLevelForm::SEAT_LIMIT) : null;
        $seatChosen = in_array($seatTyped, [PricingLevelForm::NO_LIMIT, PricingLevelForm::WHOLE, PricingLevelForm::EACH], true) ? $seatTyped : PricingLevelForm::seatLimitOf($seatLimit['seats'], $levelRows);
        $eachOffered = count($levelRows) > 1 || $seatChosen === PricingLevelForm::EACH;
    }
@endphp
@if ($seatLimit !== null)
    <x-field :form="$form" :faults="$faults" :field="PricingLevelForm::SEAT_LIMIT" label="Seat limit" type="select" width="long" :hint="PricingLevelForm::SEAT_LIMIT_HINT" testid="seatLimit">
        <option value="{{ PricingLevelForm::NO_LIMIT }}" @selected($seatChosen === PricingLevelForm::NO_LIMIT)>{{ $seatLimit['none'] }}</option>
        <option value="{{ PricingLevelForm::WHOLE }}" @selected($seatChosen === PricingLevelForm::WHOLE)>{{ $seatLimit['whole'] }}</option>
        <option value="{{ PricingLevelForm::EACH }}" data-mh-rows-at-least="{{ PricingLevelForm::FIELD }}:2" @selected($seatChosen === PricingLevelForm::EACH) @if (! $eachOffered) hidden @endif>A number for each level</option>
    </x-field>
    <x-fits :when="PricingLevelForm::SEAT_LIMIT.':'.PricingLevelForm::WHOLE" :current="$seatChosen" data-testid="wholeSeats">
        <x-field :form="$form" :faults="$faults" field="seats" label="Seats" type="number" width="short" :value="$seatLimit['seats']" :hint="$seatLimit['hint']" />
    </x-fits>
@endif
@if (($drawnField ?? null) !== null)
    <input type="hidden" name="{{ $drawnField }}" value="{{ PricingLevelForm::signatureOf($levels) }}">
@endif
<fieldset class="mb-3" data-testid="pricingLevelsField">
    <legend class="form-label">Pricing levels{{ $currency !== '' ? ', in '.$currency : '' }}</legend>
    <input type="hidden" name="{{ PricingLevelForm::DRAWN }}" value="1">
    <p class="form-hint mt-0">Each before tax. Empty is not set, and 0 is free. Add a level for each way it can be registered for, such as Regular and VIP, or a kit of each type; give each a name where there are several.</p>
    @if ($currency === '')
        <p class="text-secondary small" data-testid="noCurrency">The organization's currency could not be read just now, so a price cannot be entered. Try again in a moment.</p>
    @endif
    @if ($levelsFault !== null)
        <div class="invalid-feedback d-block mb-2" data-testid="pricingLevelsRefused">{{ $levelsFault }}</div>
    @endif
    <x-repeater :name="PricingLevelForm::FIELD" thing="pricing level" :rows="$levelRows" :blank="PricingLevelForm::BLANK" row="admin.shared.pricingLevelRow" testid="pricingLevelRow"
                :columns="['Level and description' => 'text', 'Member' => 'money', 'Nonmember' => 'money', 'Materials fee' => 'money', 'Seats' => 'count']"
                :most="8" most-words="A course or an event offers eight pricing levels at most."
                :columns-shown-when="$seatLimit !== null ? ['Seats' => ['when' => $seatsWhen, 'current' => $seatChosen]] : []"
                :with="['form' => $form, 'faults' => $faults, 'currency' => $currency, 'taxChoices' => $rowTaxChoices ?? null, 'seatsWhen' => $seatLimit !== null ? $seatsWhen : null, 'seatsCurrent' => $seatChosen ?? null]" />
</fieldset>
