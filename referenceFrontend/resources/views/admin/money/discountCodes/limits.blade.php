{{--
    A discount code's limits, for its page and the new code's page: $form the form's name, and $usesAllowed,
    $usesPerPerson, $startsOn and $endsOn what the fields hold to start with, empty for no limit or no end.
    Where $off is true each is drawn disabled with the kit's sentence, for a person who may not set them. The
    two uses are disabled while Applies by itself is ticked (data-mh-enabled-when), since a discount that
    applies by itself has no number of uses (PAY-17).
--}}
@php($off = ($off ?? false) === true)
<fieldset data-mh-enabled-when="appliesByItself:" data-testid="usesFields">
    <x-field :form="$form" :faults="$faults" field="usesAllowed" label="Uses in all" type="number" width="short" :value="$usesAllowed" hint="Empty for no limit." autocomplete="off" :no-permission="$off" />
    <x-field :form="$form" :faults="$faults" field="usesPerPerson" label="Uses for each person" type="number" width="short" :value="$usesPerPerson" hint="Empty for no limit." autocomplete="off" :no-permission="$off" />
</fieldset>
<x-field-row>
    <x-field :form="$form" :faults="$faults" field="startsOn" label="First day" type="date" width="short" :value="$startsOn" :no-permission="$off" />
    <x-field :form="$form" :faults="$faults" field="endsOn" label="Last day" type="date" width="short" :value="$endsOn" hint="Empty for no end." :no-permission="$off" />
</x-field-row>
