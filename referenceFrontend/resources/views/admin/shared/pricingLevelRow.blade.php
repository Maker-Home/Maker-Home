{{--
    One pricing level on a program's or a session's form (admin.shared.pricingLevels, drawn by
    <x-repeater> as a table): its id, hidden, where it keeps a level the record has; in the first cell its name,
    asked only where there are several, with a line of description under it; then its member's price, its
    nonmember's price and its materials fee, each in $currency, each in a cell of its own; its Seats, a
    switch No limit, on where the level has no number, and beside it while it is off the most registrations
    of it at one session (<x-fits>), which with one row is the record's own number (admin.shared.pricingLevels);
    and Remove ($remove) last.
    $place is the row's place, or App\Support\Kit\Repeater::PLACE in the template of an empty row; $row its
    values, as typed; a fault the refusal names on one of its fields is drawn under it in its cell.
    $taxChoices, where given on the forms that make a record, draws the level's own tax class of the seat and
    of the materials fee in a second row under it, one cell across the table ($span columns), each a select of
    the tax table's classes with the class of its type as its empty choice, disabled with the kit's sentence
    for a person who may not set them (App\Support\Admin\Sessions\LevelTaxClasses::IN_ROW).
--}}
@use('App\ApiClient\InvoiceLineType')
@use('App\Support\Admin\Sessions\LevelTaxClasses')
@use('App\Support\Admin\Sessions\PricingLevelForm')
@php
    $levelField = PricingLevelForm::FIELD.'.'.$place;
    $levelName = PricingLevelForm::FIELD.'['.$place.']';
    $levelSwitch = $faults->form === $form ? old($levelField.'.'.PricingLevelForm::LEVEL_NO_LIMIT) : null;
    $levelNoLimit = is_string($levelSwitch) ? $levelSwitch === '1' : trim($row['limit']) === '';
@endphp
<tr>
    <td>
        <input type="hidden" name="{{ $levelName }}[id]" value="{{ $row['id'] }}">
        <x-field :form="$form" :faults="$faults" :field="$levelField.'.name'" :name="$levelName.'[name]'" label="Level name" :value="$row['name']" autocomplete="off" />
        <x-field :form="$form" :faults="$faults" :field="$levelField.'.description'" :name="$levelName.'[description]'" label="Level description" class="form-control-sm" :value="$row['description']" placeholder="Description, optional" autocomplete="off" />
    </td>
    <td><x-field :form="$form" :faults="$faults" :field="$levelField.'.memberPrice'" :name="$levelName.'[memberPrice]'" label="A member's price" width="short" :value="$row['memberPrice']" :api-field="$levelField.'.memberPrice'" autocomplete="off" :readonly="$currency === ''" /></td>
    <td><x-field :form="$form" :faults="$faults" :field="$levelField.'.nonmemberPrice'" :name="$levelName.'[nonmemberPrice]'" label="A nonmember's price" width="short" :value="$row['nonmemberPrice']" autocomplete="off" :readonly="$currency === ''" /></td>
    <td><x-field :form="$form" :faults="$faults" :field="$levelField.'.materialsFee'" :name="$levelName.'[materialsFee]'" label="Materials fee" width="short" :value="$row['materialsFee']" placeholder="None" autocomplete="off" :readonly="$currency === ''" /></td>
    <td>
        <input type="hidden" name="{{ $levelName }}[{{ PricingLevelForm::LEVEL_NO_LIMIT }}]" value="0">
        <div class="mh-seat-limit">
        <x-field :form="$form" :faults="$faults" :field="$levelField.'.'.PricingLevelForm::LEVEL_NO_LIMIT" :name="$levelName.'['.PricingLevelForm::LEVEL_NO_LIMIT.']'" label="No limit" type="switch" value="1" :checked="$levelNoLimit" data-mh-seats-switch />
        <x-fits :when="$levelName.'['.PricingLevelForm::LEVEL_NO_LIMIT.']:'" :current="$levelNoLimit">
            <x-field :form="$form" :faults="$faults" :field="$levelField.'.limit'" :name="$levelName.'[limit]'" label="Seats at this level" type="number" width="short" :value="$row['limit']" min="0" data-mh-seats-number />
        </x-fits>
        </div>
    </td>
    {{ $remove }}
</tr>
@if (($taxChoices ?? null) !== null)
    <tr data-testid="levelTaxClasses">
        <td colspan="{{ $span }}">
            <x-field-row>
                @foreach ([[InvoiceLineType::ClassSeat, 'Tax class of the seat', 'As class seats'], [InvoiceLineType::MaterialsFee, 'Tax class of the materials fee', 'As materials fees']] as [$taxLine, $taxLabel, $taxDefault])
                    @php
                        $taxField = $levelField.'.'.LevelTaxClasses::IN_ROW.'.'.$taxLine->value;
                        $taxOld = $taxChoices['mayTax'] && $faults->form === $form ? old($taxField) : null;
                        $taxChosen = is_string($taxOld) ? $taxOld : '';
                    @endphp
                    <x-field :form="$form" :faults="$faults" :field="$taxField" :name="$levelName.'['.LevelTaxClasses::IN_ROW.']['.$taxLine->value.']'" :label="$taxLabel" type="select" :no-permission="! $taxChoices['mayTax']" :testid="'levelTaxClass-'.$taxLine->value">
                        <option value="" @selected($taxChosen === '')>{{ $taxDefault }}</option>
                        @foreach ($taxChoices['classes'] as $taxClass)
                            <option value="{{ $taxClass->key }}" @selected($taxChosen === $taxClass->key)>{{ $taxClass->name }}{{ $taxClass->taxed ? '' : ' (not taxed)' }}</option>
                        @endforeach
                    </x-field>
                @endforeach
            </x-field-row>
        </td>
    </tr>
@endif
