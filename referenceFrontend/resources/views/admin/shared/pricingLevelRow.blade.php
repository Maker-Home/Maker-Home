{{--
    One pricing level on a course's or a general event's form (admin.shared.pricingLevels, drawn by
    <x-repeater>): its id, hidden, where it keeps a level the record has; its name, asked only where there are
    several; a line of description; its member's price, its nonmember's price and its materials fee, each in
    $currency; and its Seats at this level, the most registrations of it at one event, empty for no limit. $place is the row's place, or
    App\Support\Kit\Repeater::PLACE in the template of an empty row; $row its values, as typed; a fault the
    refusal names on one of its fields is drawn beside it. $nonmemberWhy, where given, says under the
    nonmember's price when it is not sent, as for an event for members. $taxChoices, where given on the
    forms that make a record, draws the level's own tax class of the seat and of the materials fee, each a
    select of the tax table's classes with the class of its type as its empty choice, disabled with the
    kit's sentence for a person who may not set them (App\Support\Admin\Events\LevelTaxClasses::IN_ROW).
--}}
@use('App\ApiClient\InvoiceLineType')
@use('App\Support\Admin\Events\LevelTaxClasses')
@use('App\Support\Admin\Events\PricingLevelForm')
@php
    $levelField = PricingLevelForm::FIELD.'.'.$place;
    $levelName = PricingLevelForm::FIELD.'['.$place.']';
@endphp
<input type="hidden" name="{{ $levelName }}[id]" value="{{ $row['id'] }}">
<x-field :form="$form" :faults="$faults" :field="$levelField.'.name'" :name="$levelName.'[name]'" label="Level name" width="medium" :value="$row['name']" hint="Needed where there are several, such as VIP or Kit B." autocomplete="off" />
<x-field :form="$form" :faults="$faults" :field="$levelField.'.description'" :name="$levelName.'[description]'" label="Level description" :value="$row['description']" hint="One line, shown beside it. Optional." autocomplete="off" />
<x-field :form="$form" :faults="$faults" :field="$levelField.'.memberPrice'" :name="$levelName.'[memberPrice]'" label="A member's price" width="short" :value="$row['memberPrice']" :api-field="$levelField.'.memberPrice'" autocomplete="off" :readonly="$currency === ''" />
<x-field :form="$form" :faults="$faults" :field="$levelField.'.nonmemberPrice'" :name="$levelName.'[nonmemberPrice]'" label="A nonmember's price" width="short" :value="$row['nonmemberPrice']" :hint="$nonmemberWhy" autocomplete="off" :readonly="$currency === ''" />
<x-field :form="$form" :faults="$faults" :field="$levelField.'.materialsFee'" :name="$levelName.'[materialsFee]'" label="Materials fee" width="short" :value="$row['materialsFee']" hint="Empty is none." autocomplete="off" :readonly="$currency === ''" />
<x-field :form="$form" :faults="$faults" :field="$levelField.'.limit'" :name="$levelName.'[limit]'" label="Seats at this level" type="number" width="short" :value="$row['limit']" placeholder="No limit" />
@if (($taxChoices ?? null) !== null)
    <div data-testid="levelTaxClasses">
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
    </div>
@endif
