{{--
    The pricing levels of a course or a general event, on the forms that make and change them (docs/design.md
    EVT-43, App\Support\Admin\Events\PricingLevelForm): one row for each level it offers, or one empty row for a
    new record, each a name, a line of description, a member's price, a nonmember's price, a materials fee and
    the most registrations of it at one event, with Remove, and "+ Add pricing level" under them (<x-repeater>,
    admin.shared.pricingLevelRow), eight at most. The levels are a table, one row each under the columns' head,
    and on a phone each stands as a small card; the hint under the legend says once what the fields take. A level's name is asked only where there are several: with
    one, it may be left empty and no page names it. Each price is typed in $currency, the organization's
    currency (empty where it could not be read, and then no price can be typed); empty is not set, never
    zero. $form is the form's name; $levels the record's levels as the API answered them, or null for a new
    one; $drawnField, where given, the name of the hidden field that carries what the form drew, so a change
    sends the levels only where they were typed otherwise. After a refusal, or a press of Add or Remove with
    script off, the rows are drawn as they were typed. A refusal of the whole list is drawn above the rows,
    and one of a row's field beside that field. $rowTaxChoices, given on the forms that make a course or a
    general event (App\Http\Controllers\Admin\Events\EventTaxClasses::choices()), draws each row's own tax
    class of the seat and of the materials fee, since a level has no id until it is made
    (App\Support\Admin\Events\LevelTaxClasses); null draws none.
--}}
@use('App\Support\Admin\Events\PricingLevelForm')
@php
    $levelsTyped = $faults->form === $form && is_array(old(PricingLevelForm::FIELD));
    $levelRows = $levelsTyped ? PricingLevelForm::rowsTyped(old(PricingLevelForm::FIELD)) : PricingLevelForm::rowsOf($levels);
    $levelsFault = $faults->fieldFor($form, PricingLevelForm::FIELD);
@endphp
@if (($drawnField ?? null) !== null)
    <input type="hidden" name="{{ $drawnField }}" value="{{ PricingLevelForm::signatureOf($levels) }}">
@endif
<fieldset class="mb-3" data-testid="pricingLevelsField">
    <legend class="form-label">Pricing levels{{ $currency !== '' ? ', in '.$currency : '' }}</legend>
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
                :with="['form' => $form, 'faults' => $faults, 'currency' => $currency, 'taxChoices' => $rowTaxChoices ?? null]" />
</fieldset>
