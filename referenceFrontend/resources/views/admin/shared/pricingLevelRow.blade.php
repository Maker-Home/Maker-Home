{{--
    One pricing level on a course's or a general event's form (admin.shared.pricingLevels, drawn by
    <x-repeater>): its id, hidden, where it keeps a level the record has; its name, asked only where there are
    several; a line of description; its member's price, its nonmember's price and its materials fee, each in
    $currency; and its number, the most registrations of it at one event. $place is the row's place, or
    App\Support\Kit\Repeater::PLACE in the template of an empty row; $row its values, as typed; a fault the
    refusal names on one of its fields is drawn beside it. $nonmemberWhy, where given, says under the
    nonmember's price when it is not sent, as for an event for members.
--}}
@use('App\Support\Admin\Events\PricingLevelForm')
@php
    $levelField = PricingLevelForm::FIELD.'.'.$place;
    $levelName = PricingLevelForm::FIELD.'['.$place.']';
@endphp
<input type="hidden" name="{{ $levelName }}[id]" value="{{ $row['id'] }}">
<div class="row g-2">
    <div class="col-md-4">
        <x-field :form="$form" :faults="$faults" :field="$levelField.'.name'" :name="$levelName.'[name]'" label="Level name" :value="$row['name']" hint="Needed where there are several, such as VIP or Kit B." autocomplete="off" />
    </div>
    <div class="col-md-8">
        <x-field :form="$form" :faults="$faults" :field="$levelField.'.description'" :name="$levelName.'[description]'" label="Level description" :value="$row['description']" hint="One line, shown beside it. Optional." autocomplete="off" />
    </div>
    <div class="col-6 col-md-3">
        <x-field :form="$form" :faults="$faults" :field="$levelField.'.memberPrice'" :name="$levelName.'[memberPrice]'" label="A member's price" :value="$row['memberPrice']" :api-field="$levelField.'.memberPrice'" autocomplete="off" :readonly="$currency === ''" />
    </div>
    <div class="col-6 col-md-3">
        <x-field :form="$form" :faults="$faults" :field="$levelField.'.nonmemberPrice'" :name="$levelName.'[nonmemberPrice]'" label="A nonmember's price" :value="$row['nonmemberPrice']" :hint="$nonmemberWhy" autocomplete="off" :readonly="$currency === ''" />
    </div>
    <div class="col-6 col-md-3">
        <x-field :form="$form" :faults="$faults" :field="$levelField.'.materialsFee'" :name="$levelName.'[materialsFee]'" label="Materials fee" :value="$row['materialsFee']" hint="Empty is none." autocomplete="off" :readonly="$currency === ''" />
    </div>
    <div class="col-6 col-md-3">
        <x-field :form="$form" :faults="$faults" :field="$levelField.'.limit'" :name="$levelName.'[limit]'" label="Most registrations" type="number" :value="$row['limit']" hint="Empty is no number of its own." />
    </div>
</div>
