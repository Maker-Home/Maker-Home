{{--
    A discount code's limits, for its page and the new code's page: $form the form's name, and $usesAllowed,
    $usesPerPerson, $startsOn and $endsOn what the fields hold to start with, empty for no limit or no end.
    Where $off is true each is drawn disabled with the kit's sentence, for a person who may not set them.
--}}
@php($off = ($off ?? false) === true)
<x-field :form="$form" :faults="$faults" field="usesAllowed" label="Uses in all" type="number" :value="$usesAllowed" hint="Empty for no limit." autocomplete="off" :no-permission="$off" />
<x-field :form="$form" :faults="$faults" field="usesPerPerson" label="Uses for each person" type="number" :value="$usesPerPerson" hint="Empty for no limit." autocomplete="off" :no-permission="$off" />
<x-field :form="$form" :faults="$faults" field="startsOn" label="First day" type="date" :value="$startsOn" :no-permission="$off" />
<x-field :form="$form" :faults="$faults" field="endsOn" label="Last day" type="date" :value="$endsOn" hint="Empty for no end." :no-permission="$off" />
